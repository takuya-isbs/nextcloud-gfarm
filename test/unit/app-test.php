<?php
// Unit test of files_external_gfarm.  Run by test/unit/run.sh in a
// container: /gf and /tmp/fake are erased.
declare(strict_types=1);

require __DIR__ . '/stubs.php';
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) {
	if ((error_reporting() & $no) === 0) {
		return true;  // suppressed by "@"
	}
	throw new ErrorException($msg, 0, $no, $file, $line);
});
spl_autoload_register(function ($class) {
	$prefix = 'OCA\\Files_external_gfarm\\';
	if (str_starts_with($class, $prefix)) {
		$f = __DIR__ . '/../../nextcloud/app-gfarm/html/custom_apps/files_external_gfarm/lib/'
			. str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($f)) {
			require_once $f;
		}
	}
});

use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\BackendService;
use OCA\Files_External\Service\GlobalStoragesService;
use OCA\Files_external_gfarm\Auth\AuthMechanismGfarm as Auth;
use OCA\Files_external_gfarm\Auth\XOAuth2JWTAgent;
use OCA\Files_external_gfarm\Backend\Gfarm as Backend;
use OCA\Files_external_gfarm\Cron\MountpointsCleanup;
use OCA\Files_external_gfarm\Storage\Gfarm;
use OCP\Files\StorageAuthException;
use OCP\Files\StorageNotAvailableException;

const FAKE = '/tmp/fake';
const URL1 = 'https://jwt1.example.org';
const URL2 = 'https://jwt2.example.org';
const PASSWORD = 'secret-passphrase';
const SHARED = 'gfarm_shared_key';
const MYPROXY = 'gfarm_gsi_myproxy';
const JWT = 'gfarm_xoauth2_jwtagent';
const GFSTATUS_ALL = "client auth gsi     : available\nclient auth tls     : available\n"
	. "client auth kerberos: not available\nclient auth sasl    : available\n";

// ---------------------------------------------------------------- helpers

class Config implements OCP\IConfig {
	public array $values = ['secret' => 'instance-secret', 'debug' => false];
	public function getSystemValue($k, $default = '') { return $this->values[$k] ?? $default; }
}
class Server {
	public array $services = [];
	public function get($class) { return $this->services[$class]; }
}
class User implements OCP\IUser {
	public function __construct(private string $uid) {}
	public function getUID() { return $this->uid; }
}
class L10N implements OCP\IL10N {
	public function t($s) { return $s; }
}
class Clock implements OCP\AppFramework\Utility\ITimeFactory {}

$config = null;
$failures = [];
$count = 0;

function same($expected, $actual, string $label): void {
	global $failures;
	if ($expected !== $actual) {
		$failures[] = "$label: expected " . var_export($expected, true)
			. ', actual ' . var_export($actual, true);
	}
}

// returns the class of the exception, or null
function thrown(callable $f, ?string &$message = null): ?string {
	try {
		$f();
	} catch (Throwable $e) {
		$message = $e->getMessage();
		return get_class($e);
	}
	return null;
}

function fake(string $name, ?string $out, int $status = 0, int $sleep = 0): void {
	@unlink(FAKE . "/$name.out");
	@unlink(FAKE . "/$name.sleep");
	if ($out !== null) {
		file_put_contents(FAKE . "/$name.out", $out);
	}
	if ($sleep > 0) {
		file_put_contents(FAKE . "/$name.sleep", "$sleep");
	}
	file_put_contents(FAKE . "/$name.status", "$status");
}

function called(): array {
	return is_file(FAKE . '/log') ? file(FAKE . '/log', FILE_IGNORE_NEW_LINES) : [];
}

// names of the called commands (gfarm-mount: with the mode)
function called_names(): array {
	return array_map(function ($l) {
		$a = explode(' ', $l);
		return $a[0] === 'gfarm-mount' ? "$a[0] $a[1]" : $a[0];
	}, called());
}

function reset_all(): void {
	global $config;
	foreach (['/gf', FAKE] as $dir) {
		exec('find ' . $dir . ' -mindepth 1 -delete');
	}
	foreach (['JWT_SERVER_URLS=' . URL1 . ',' . URL2, 'JWT_AGENT_MAX_PER_USER',
			'GFARM_MOUNT_TIMEOUT', 'GFARM_ALLOW_INSECURE_CONN'] as $e) {
		putenv($e);
	}
	$config = new Config();
	OC::$server = new Server();
	OC::$server->services = [
		OCP\IConfig::class => $config,
		GlobalStoragesService::class => new GlobalStoragesService(),
	];
	TestLog::$messages = [];
	fake('gfstatus', GFSTATUS_ALL);
}

function test(string $id, string $desc, callable $f): void {
	global $failures, $count;
	$failures = [];
	$count++;
	reset_all();
	try {
		$f();
	} catch (Throwable $e) {
		$failures[] = get_class($e) . ': ' . $e->getMessage()
			. ' at ' . basename($e->getFile()) . ':' . $e->getLine();
	}
	echo '  ', $failures ? 'FAIL' : 'PASS', ": $id $desc\n";
	foreach ($failures as $m) {
		echo "        $m\n";
	}
	if ($failures) {
		$GLOBALS['failed'] = true;
	}
}

function options(string $scheme = SHARED, array $override = []): array {
	return $override + [
		'gfarm_dir' => '/home/alice', 'user' => 'alice', 'password' => PASSWORD,
		'manipulated' => true, 'mount_type' => 2, 'storage_owner' => 'alice',
		'mount' => false, "scheme_$scheme" => true];
}

function storage(string $scheme = SHARED, array $override = []): Gfarm {
	return new Gfarm(options($scheme, $override));
}

if (getenv('UNIT_AGENT_CONCURRENT_CHILD') === '1') {
	$config = new Config();
	$GLOBALS['config'] = $config;
	OC::$server = new Server();
	OC::$server->services = [
		OCP\IConfig::class => $config,
		GlobalStoragesService::class => new GlobalStoragesService(),
	];
	TestLog::$messages = [];
	putenv('JWT_SERVER_URLS=' . URL1 . ',' . URL2);
	$o = null;
	try {
		storage(JWT, ['storage_owner' => 'alice'])->auth->logon($o);
		exit(0);
	} catch (StorageAuthException $e) {
		exit(1);
	} catch (\Throwable $e) {
		fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
		exit(2);
	}
}

function call(object $o, string $method, ...$args) {
	$m = new ReflectionMethod($o, $method);
	if (PHP_VERSION_ID < 80100) {
		$m->setAccessible(true);
	}
	return $m->invoke($o, ...$args);
}

// ------------------------------------------------------------- parameters

const DIRS = [
	['/', true], ['/home/alice', true], ['/home/a b', true], ['/日本語', true],
	['', false], ['home/alice', false], [null, false], [1, false],
	['/a,allow_other', false], ['/a\\b', false], ["/a\nb", false], ["/a\x7f", false],
];
const USERS = [
	['alice', true], ['a.b-c@example.org', true],
	['', false], [null, false], [1, false], ['a b', false], ["a\nb", false],
	["a\tb", false], ["a\x01", false], ["a\x7f", false], ['alice/dir', false],
];

test('UNIT-PARAM-001', 'insecure connection is allowed only by the administrator', function () {
	$b = new Backend(new L10N(), new OCA\Files_External\Lib\Auth\Password\Password());
	foreach ([[null, false], ['', false], ['0', false], ['true', false], ['1', true]] as [$env, $allowed]) {
		putenv('GFARM_ALLOW_INSECURE_CONN' . ($env === null ? '' : "=$env"));
		foreach ([[true, false], [1, false], [false, true], [null, true]] as [$insecure, $valid]) {
			$label = json_encode([$env, $insecure]);
			$opts = ['gfarm_dir' => '/a', 'insecureconn' => $insecure];
			same($valid || $allowed, $b->validateStorage(new StorageConfig($opts)), "save $label");
			same($valid || $allowed ? null : InvalidArgumentException::class,
				thrown(fn () => storage(SHARED, $opts)), "use $label");
		}
	}
});
test('UNIT-PARAM-002', 'invalid parameters are rejected on save', function () {
	$b = new Backend(new L10N(), new OCA\Files_External\Lib\Auth\Password\Password());
	foreach (DIRS as [$v, $valid]) {
		same($valid, $b->validateStorage(new StorageConfig(['gfarm_dir' => $v])), json_encode($v));
	}
	$a = new Auth();
	foreach (USERS as [$v, $valid]) {
		same($valid, $a->validateStorage(new StorageConfig(['user' => $v])), json_encode($v));
	}
});
test('UNIT-PARAM-003', 'invalid parameters are rejected on use', function () {
	foreach (['gfarm_dir' => DIRS, 'user' => USERS, 'password' => [['', false], [null, false]]] as $k => $cases) {
		foreach ($cases as [$v, $valid]) {
			same($valid ? null : InvalidArgumentException::class,
				thrown(fn () => storage(SHARED, [$k => $v])), "$k " . json_encode($v));
		}
	}
	same([], array_diff(called_names(), ['gfstatus']), 'commands');
});

// ----------------------------------------------------------------- schemes

test('UNIT-SCHEME-001', 'type and method for each authentication scheme', function () {
	putenv('GFARM_ALLOW_INSECURE_CONN=1');
	foreach ([[SHARED, 'sharedsecret', 'S', 's'], [MYPROXY, 'myproxy', 'G', 'g'],
			[JWT, 'jwt-agent', 'A', 'a']] as [$scheme, $type, $secure, $insecure]) {
		foreach ([[false, $secure], [true, $insecure]] as [$insec, $method]) {
			$s = storage($scheme, ['insecureconn' => $insec]);
			same($scheme, $s->auth_scheme, 'scheme');
			same($type, $s->auth->type, "$scheme type");
			same($method, $s->auth->auth_method(), "$scheme method");
		}
	}
});
test('UNIT-SCHEME-002', 'unknown or unimplemented schemes are rejected', function () {
	foreach (['unknown', 'gfarm_gsi_x509proxy'] as $scheme) {
		same(InvalidArgumentException::class, thrown(fn () => storage($scheme)), $scheme);
	}
});
test('UNIT-SCHEME-003', 'schemes not supported by Gfarm are rejected', function () {
	fake('gfstatus', str_replace(': available', ': not available', GFSTATUS_ALL));
	putenv('GFARM_ALLOW_INSECURE_CONN=1');
	foreach ([[SHARED, false, true], [SHARED, true, false], [MYPROXY, false, true], [JWT, false, true]]
			as [$scheme, $insec, $rejected]) {
		same($rejected ? StorageAuthException::class : null,
			thrown(fn () => storage($scheme, ['insecureconn' => $insec])), "$scheme insecure=" . json_encode($insec));
	}
});

test('UNIT-SCHEME-004', 'schemes of the backend are supported by the storage and gfarm-mount', function () {
	$b = new Backend(new L10N(), new OCA\Files_External\Lib\Auth\Password\Password());
	same([SHARED, MYPROXY, JWT], $b->auth_schemes, 'schemes of the backend');
	// types in "case" of check_auth()
	preg_match_all('/^ +([a-z|-]+)\)$/m', file_get_contents(__DIR__ . '/../../nextcloud/gfarm-mount'), $m);
	$types = explode('|', implode('|', $m[1]));
	foreach ($b->auth_schemes as $scheme) {
		same(true, in_array(storage($scheme)->auth->type, $types, true), "$scheme in gfarm-mount");
	}
});

// --------------------------------------------------- options of the storage

test('UNIT-OPTION-001', 'mount type and owner of the storage', function () {
	$alice = new User('alice');
	foreach ([
		// type, applicable users, session user => type, owner
		[null, [], null, 1, '__ADMIN__'], [null, [], $alice, 2, 'alice'],
		[1, ['bob'], null, 1, '__ADMIN__'], [1, [], $alice, 1, '__ADMIN__'],
		[2, ['bob'], null, 2, 'bob'], [2, ['bob'], $alice, 2, 'bob'], [2, [], $alice, 2, 'alice'],
	] as $i => [$type, $users, $session, $x_type, $x_owner]) {
		$c = new StorageConfig([], $type, $users);
		(new Auth())->setScheme(SHARED)->manipulateStorageConfig($c, $session);
		same(['scheme_' . SHARED => true, 'manipulated' => true, 'mount_type' => $x_type,
			'storage_owner' => $x_owner], $c->options, "case $i");
	}
});
test('UNIT-OPTION-002', 'personal storage without a valid owner is rejected', function () {
	foreach ([[], ['__ADMIN__']] as $users) {
		$c = new StorageConfig([], 2, $users);
		same(UnexpectedValueException::class,
			thrown(fn () => (new Auth())->setScheme(SHARED)->manipulateStorageConfig($c)), json_encode($users));
	}
});

// ---------------------------------------------------------- jwt-server URL

test('UNIT-JWTURL-001', 'list of the allowed URLs, and visibility', function () {
	foreach ([[null, []], ['', []], [' , ,', []], [URL1, [URL1]],
			[' ' . URL1 . '/ ,' . URL2 . '//', [URL1, URL2]]] as [$env, $list]) {
		putenv('JWT_SERVER_URLS' . ($env === null ? '' : "=$env"));
		same($list, XOAuth2JWTAgent::allowed_jwt_server_urls(), json_encode($env));
		same($list ? BackendService::VISIBILITY_DEFAULT : BackendService::VISIBILITY_NONE,
			(new XOAuth2JWTAgent(new L10N()))->visibility, 'visibility ' . json_encode($env));
	}
});
test('UNIT-JWTURL-002', 'only the allowed URLs are used', function () {
	$a = new XOAuth2JWTAgent(new L10N());
	foreach ([[null, URL1], ['', URL1], [' ', URL1], [URL2, URL2], [' ' . URL2 . '/ ', URL2],
			['https://evil.example.org', null], [URL1 . '/path', null], [URL1 . '.evil.example.org', null],
			['http://jwt1.example.org', null], [URL1 . ',' . URL2, null]] as [$url, $resolved]) {
		same($resolved, XOAuth2JWTAgent::resolve_jwt_server_url($url), json_encode($url));
		same($resolved !== null, $a->validateStorage(new StorageConfig(['user' => 'alice', 'url' => $url])),
			'save ' . json_encode($url));
	}
	same(false, $a->validateStorage(new StorageConfig(['user' => 'a b'])), 'invalid username');
	putenv('JWT_SERVER_URLS');
	same(null, XOAuth2JWTAgent::resolve_jwt_server_url(''), 'not configured');
});
test('UNIT-JWTURL-003', 'logon does not run jwt-agent for a URL not allowed', function () {
	$s = storage(JWT, ['url' => 'https://evil.example.org']);
	same(StorageAuthException::class, thrown(function () use ($s) { $s->auth->logon($o); }), 'not allowed');
	putenv('JWT_SERVER_URLS');
	$s = storage(JWT);
	same(StorageAuthException::class, thrown(function () use ($s) { $s->auth->logon($o); }), 'not configured');
	same(['gfstatus'], called_names(), 'commands');
});

// ------------------------------------------------------- ID and mountpoint

test('UNIT-ID-001', 'storage ID is not changed (compatibility)', function () {
	putenv('GFARM_ALLOW_INSECURE_CONN=1');
	// sha1 of <method><user><gfarm_dir><SEC|INSEC>
	foreach ([[SHARED, false, 'Salice/home/aliceSEC'], [SHARED, true, 'salice/home/aliceINSEC'],
			[MYPROXY, false, 'Galice/home/aliceSEC'], [JWT, false, 'Aalice/home/aliceSEC']]
			as [$scheme, $insec, $src]) {
		same('gfarm::' . sha1($src), storage($scheme, ['insecureconn' => $insec])->getId(), $src);
	}
	same(storage()->getId(), storage(SHARED, ['password' => 'other', 'url' => URL2])->getId(),
		'independent of the password and the URL');
});
test('UNIT-ID-002', 'name of the mountpoint', function () {
	foreach ([['alice', '/home/alice', 'S_alice_alice'], ['a.b@c-d', '/x/y.z w', 'S_abcd_yzw'],
			['alice', '/', 'S_alice_'], ['abcdefghijklmnopqrst', '/0123456789012345678', 'S_abcdefghijklmn.._01234567890123..'],
			] as [$user, $dir, $prefix]) {
		$mp = storage(SHARED, ['user' => $user, 'gfarm_dir' => $dir])->mountpoint;
		same(1, preg_match('#^/gf/' . preg_quote($prefix, '#') . '_[A-Za-z0-9+-]{27}$#', $mp), "$prefix: $mp");
	}
});
test('UNIT-ID-003', 'mountpoint depends on the password, the URL and the secret', function () {
	global $config;
	$list = [storage()->mountpoint, storage(SHARED, ['password' => 'other'])->mountpoint,
		storage(SHARED, ['url' => URL2])->mountpoint, storage(SHARED, ['gfarm_dir' => '/x/alice'])->mountpoint];
	same($list[0], storage()->mountpoint, 'same parameters');
	$config->values['secret'] = 'other';
	$list[] = storage()->mountpoint;
	same(5, count(array_unique($list)), 'unique');
	$config->values['secret'] = '';
	same(StorageNotAvailableException::class, thrown(fn () => storage()), 'no secret');
});

// --------------------------------------------------------------- messages

test('UNIT-MASK-001', 'hash of the mountpoint is masked', function () {
	$n = 0;
	foreach (file(__DIR__ . '/mask-hash-cases.txt', FILE_IGNORE_NEW_LINES) as $line) {
		if ($line[0] !== '#') {
			[$in, $out] = explode("\t", $line);
			same($out, Gfarm::mask_hash($in), $in);
			$n++;
		}
	}
	same(true, $n > 0, 'cases');
});
test('UNIT-MASK-002', 'logs and exceptions have neither the hash nor the password', function () {
	global $config;
	$config->values['debug'] = true;
	fake('gfarm-mount-CHECK_AUTH_MOUNT', null, 1);
	$mp = storage(JWT)->mountpoint;
	fake('gfarm-mount-REMOUNT', "failed: $mp\n", 1);
	same(StorageAuthException::class, thrown(fn () => storage(JWT, ['mount' => true]), $message), 'exception');
	$all = implode("\n", TestLog::$messages) . $message;
	same(true, str_contains($message, 'gfarm mount failed'), 'message');
	same(false, str_contains($all, substr($mp, -27)), 'hash');
	same(false, str_contains($all, PASSWORD), 'password');
});

// ----------------------------------------------- files for authentication

function auth_lines(string $enabled): string {
	$o = '';
	foreach (['s' => 'sharedsecret', 'S' => 'tls_sharedsecret', 'T' => 'tls_client_certificate',
			'g' => 'gsi_auth', 'G' => 'gsi', 'k' => 'kerberos_auth', 'K' => 'kerberos',
			'a' => 'sasl_auth', 'A' => 'sasl'] as $m => $name) {
		// kerberos is not available in GFSTATUS_ALL
		$o .= (strtolower((string)$m) === 'k' ? '# ' : '') . 'auth ' . ($m === $enabled ? 'enable' : 'disable') . " $name *\n";
	}
	return $o;
}
test('UNIT-CONF-001', 'files for each authentication scheme', function () {
	putenv('GFARM_ALLOW_INSECURE_CONN=1');
	foreach ([[SHARED, 'S', 's'], [MYPROXY, 'G', 'g'], [JWT, 'A', 'a']] as [$scheme, $secure, $insecure]) {
		foreach ([[false, $secure], [true, $insecure]] as [$insec, $method]) {
			$s = storage($scheme, ['insecureconn' => $insec]);
			$mp = $s->mountpoint;
			$files = ["$mp.gfarm2.conf" => [
				SHARED => "shared_key_file   \"$mp.gfarm_shared_key\"\nlocal_user_map    \"$mp.gfarm_usermap\"\n",
				MYPROXY => '', JWT => "sasl_mechanisms   XOAUTH2\n"][$scheme] . auth_lines($method)];
			if ($scheme === SHARED) {
				$files["$mp.gfarm_shared_key"] = PASSWORD . "\n";
				$files["$mp.gfarm_usermap"] = "alice www-data\n";
			}
			same(true, (bool)$s->auth->conf_init(), 'conf_init');
			same(array_keys($files), glob("$mp.*"), "$scheme files");
			foreach ($files as $f => $content) {
				same($content, file_get_contents($f), "$scheme $method $f");
				same('0600', substr(sprintf('%o', fileperms($f)), -4), "mode of $f");
			}
		}
	}
});
test('UNIT-CONF-002', 'whether the files are ready', function () {
	foreach ([
		// The shared key is removed after it is converted by gfkey
		[SHARED, ['.gfarm2.conf', '.gfarm_usermap'], true],
		[SHARED, ['.gfarm2.conf', '.gfarm_usermap', '.gfarm_shared_key'], false],
		[SHARED, ['.gfarm2.conf'], false], [SHARED, [], false],
		[MYPROXY, ['.gfarm2.conf', '.x509_proxy_cert'], true], [MYPROXY, ['.gfarm2.conf'], false],
		[JWT, ['.gfarm2.conf'], true], [JWT, [], false],
	] as [$scheme, $files, $ready]) {
		$s = storage($scheme);
		array_map('unlink', glob("$s->mountpoint.*"));
		foreach ($files as $f) {
			touch($s->mountpoint . $f);
		}
		same($ready, $s->auth->conf_ready(), $scheme . json_encode($files));
	}
});

// ------------------------------------- detection of authentication methods

function saved(): array {
	$r = [];
	foreach (['GSI', 'TLS', 'KERBEROS', 'SASL'] as $t) {
		$f = "/gf/SUPPORT_AUTH_TYPE_$t";
		$r[] = is_file($f) ? file_get_contents($f) : null;
	}
	return $r;
}
test('UNIT-DETECT-001', 'result of gfstatus is saved and reused', function () {
	storage();
	storage(JWT);
	same(['1', '1', '0', '1'], saved(), 'saved');
	same(['gfstatus'], called_names(), 'gfstatus is run once');
});
test('UNIT-DETECT-002', 'failed result is not saved', function () {
	fake('gfstatus', null, 1);
	same(null, thrown(fn () => storage(MYPROXY)), 'GSI is available (Gfarm 2.7)');
	same(StorageAuthException::class, thrown(fn () => storage(JWT)), 'SASL is not available');
	same([null, null, null, null], saved(), 'saved');
	fake('gfstatus', GFSTATUS_ALL);
	same(null, thrown(fn () => storage(JWT)), 'after recovery');
	same(['1', '1', '0', '1'], saved(), 'saved after recovery');
});
test('UNIT-DETECT-003', 'timeout is a temporary error, and is not saved', function () {
	putenv('GFARM_MOUNT_TIMEOUT=1');
	fake('gfstatus', GFSTATUS_ALL, 0, 30);
	same(StorageNotAvailableException::class, thrown(fn () => storage(), $m), 'exception');
	same(true, str_contains((string)$m, 'gfstatus -S timed out after 1 seconds'), (string)$m);
	same([null, null, null, null], saved(), 'saved');
});

// ---------------------------------------------------------------- timeout

test('UNIT-TIMEOUT-001', 'GFARM_MOUNT_TIMEOUT', function () {
	foreach ([[null, 60], ['', 60], [' ', 60], ['5', 5], ['0', 0], ['-1', 0], ['abc', 0]] as [$env, $sec]) {
		putenv('GFARM_MOUNT_TIMEOUT' . ($env === null ? '' : "=$env"));
		same($sec, Gfarm::command_timeout(), json_encode($env));
	}
	same('cmd', Gfarm::with_timeout('cmd', 0), 'no timeout');
	same('timeout -k 10 5 cmd', Gfarm::with_timeout('cmd', 5), 'timeout');
	foreach ([[124, 5, true], [137, 5, true], [0, 5, false], [1, 5, false], [124, 0, false]] as [$rc, $sec, $x]) {
		same($x, Gfarm::is_timeout($rc, $sec), "status $rc timeout $sec");
	}
});
test('UNIT-TIMEOUT-002', 'hung commands are stopped with their child processes', function () {
	putenv('GFARM_MOUNT_TIMEOUT=1');
	foreach (['gfarm-mount' => fn () => storage(JWT, ['mount' => true]),
			'jwt-agent' => function () { storage(JWT)->auth->logon($o); },
			'myproxy-logon' => function () { storage(MYPROXY)->auth->logon($o); }] as $name => $f) {
		fake($name, null, 0, 31);
		$t = microtime(true);
		same(StorageNotAvailableException::class, thrown($f), "$name exception");
		same(true, microtime(true) - $t < 5, "$name time");
		$n = 0;
		foreach (glob('/proc/[0-9]*/cmdline') as $p) {
			$n += (int)str_contains((string)@file_get_contents($p), "sleep\x0031");
		}
		same(0, $n, "$name child processes");
	}
});

// ------------------------------------------------------------------ mount

test('UNIT-MOUNT-001', 'commands for each state of the storage', function () {
	$check = 'gfarm-mount CHECK_AUTH_MOUNT';
	$umount = ['fusermount'];
	foreach ([
		// scheme, CHECK_AUTH_MOUNT, logon, CHECK_AUTH, REMOUNT => commands, error
		'mounted' => [JWT, 0, 0, 0, 0, [$check], null],
		'not mounted' => [JWT, 1, 0, 0, 0, [$check, 'gfarm-mount REMOUNT'], null],
		'mount failed' => [JWT, 1, 0, 0, 1, [$check, 'gfarm-mount REMOUNT', ...$umount], 'gfarm mount failed'],
		'not authenticated' => [JWT, 2, 0, 0, 0,
			[$check, 'jwt-agent', 'gfarm-mount CHECK_AUTH', 'gfarm-mount REMOUNT'], null],
		'logon failed' => [JWT, 2, 1, 0, 0, [$check, 'jwt-agent', ...$umount], 'logon failed'],
		'authentication failed' => [JWT, 2, 0, 1, 0,
			[$check, 'jwt-agent', 'gfarm-mount CHECK_AUTH', ...$umount], 'authentication failed'],
		'shared key' => [SHARED, 2, 0, 0, 0, [$check, 'gfarm-mount CHECK_AUTH', 'gfarm-mount REMOUNT'], null],
		'myproxy' => [MYPROXY, 2, 0, 0, 0,
			[$check, 'myproxy-logon', 'gfarm-mount CHECK_AUTH', 'gfarm-mount REMOUNT'], null],
	] as $name => [$scheme, $check_rc, $logon_rc, $auth_rc, $mount_rc, $commands, $error]) {
		storage($scheme);  // detection of authentication methods
		fake('gfarm-mount-CHECK_AUTH_MOUNT', null, $check_rc);
		fake('gfarm-mount-CHECK_AUTH', null, $auth_rc);
		fake('gfarm-mount-REMOUNT', null, $mount_rc);
		fake('jwt-agent', null, $logon_rc);
		@unlink(FAKE . '/log');
		$message = null;
		same($error === null ? null : StorageAuthException::class,
			thrown(fn () => storage($scheme, ['mount' => true]), $message), "$name: exception");
		same(true, $error === null || str_contains((string)$message, $error), "$name: $message");
		same($commands, called_names(), "$name: commands");
		same($error === null, glob('/gf/[SGA]_*') !== [], "$name: files are removed on error");
		exec('rm -rf /gf/[SGA]_*');
	}
});
test('UNIT-MOUNT-002', 'arguments of gfarm-mount are escaped', function () {
	$dir = "/a b'; touch /tmp/fake/injected; '\$(id)";
	$s = storage(JWT, ['mount' => true, 'gfarm_dir' => $dir]);
	$mp = $s->mountpoint;
	same("gfarm-mount CHECK_AUTH_MOUNT $dir $mp jwt-agent $mp.gfarm2.conf /dev/null $mp.jwt/token.jwt $s->debug_traceid",
		called()[1] ?? null, 'command');
	same(false, file_exists(FAKE . '/injected'), 'injection');
});
test('UNIT-MOUNT-003', 'unmounted directory is not served', function () {
	$s = storage(SHARED, ['mount' => true]);
	$methods = ['opendir' => [''], 'getMetaData' => [''], 'fopen' => ['a', 'r'], 'mkdir' => ['a'],
		'touch' => ['a'], 'file_exists' => [''], 'is_dir' => [''], 'stat' => [''],
		'rmdir' => ['a'], 'is_file' => ['a'], 'filetype' => ['a'], 'filesize' => ['a'],
		'filemtime' => ['a'], 'file_get_contents' => ['a'], 'file_put_contents' => ['a', 'x'],
		'unlink' => ['a'], 'rename' => ['a', 'b'], 'copy' => ['a', 'b'], 'writeStream' => ['a', null]];
	foreach ($methods as $m => $args) {
		same(StorageNotAvailableException::class, thrown(fn () => $s->$m(...$args)), "$m not mounted");
	}
	$s->mountpoint = '/dev/shm';  // another device than the parent directory
	foreach ($methods as $m => $args) {
		same(null, thrown(fn () => $s->$m(...$args)), "$m mounted");
	}
	$s->mountpoint = '/gf/not-found';
	$cache = new ReflectionProperty($s, 'mounted_checked_at');
	if (PHP_VERSION_ID < 80100) {
		$cache->setAccessible(true);
	}
	$cache->setValue($s, 0);
	same(StorageNotAvailableException::class, thrown(fn () => $s->stat('')), 'no directory');
});

// -------------------------------------------------------------- jwt-agent

test('UNIT-AGENT-001', 'arguments and passphrase of jwt-agent', function () {
	foreach ([['60', ' -t 90'], ['0', '']] as [$timeout, $opt]) {
		putenv("GFARM_MOUNT_TIMEOUT=$timeout");
		$s = storage(JWT, ['url' => URL2 . '/']);
		@unlink(FAKE . '/log');
		same(true, $s->auth->logon($o), 'logon');
		same(['jwt-agent -s ' . URL2 . ' -l alice' . $opt], called(), 'arguments');
		same('stdin=' . PASSWORD . "\nJWT_USER_PATH=$s->mountpoint.jwt/token.jwt\n",
			file_get_contents(FAKE . '/jwt-agent.input'), 'passphrase and path');
	}
	fake('jwt-agent', null, 1);
	same(false, storage(JWT)->auth->logon($o), 'failure');
});
test('UNIT-AGENT-002', 'JWT_AGENT_MAX_PER_USER', function () {
	foreach ([
		// limit, owner, number of the other storages of alice => allowed
		[null, 'alice', 4, true], [null, 'alice', 5, false], ['', 'alice', 5, false],
		['1', 'alice', 0, true], ['1', 'alice', 1, false], ['0', 'alice', 20, true],
		['1', 'bob', 5, true], ['1', '__ADMIN__', 5, true],
	] as [$max, $owner, $n, $allowed]) {
		$label = json_encode([$max, $owner, $n]);
		exec('rm -rf /gf/*.jwt');
		for ($i = 0; $i < $n; $i++) {
			mkdir("/gf/A_alice_{$i}.jwt");
			file_put_contents("/gf/A_alice_{$i}.jwt/owner", 'alice');
		}
		putenv('JWT_AGENT_MAX_PER_USER' . ($max === null ? '' : "=$max"));
		$s = storage(JWT, ['storage_owner' => $owner]);
		same($allowed ? null : StorageAuthException::class,
			thrown(function () use ($s) { $s->auth->logon($o); }), $label);
		$dir = "$s->mountpoint.jwt";
		same($allowed && $owner !== '__ADMIN__', is_file("$dir/owner"), "$label owner file");
		if (is_file("$dir/owner")) {
			same([$owner, '0700', '0600'], [file_get_contents("$dir/owner"),
				substr(sprintf('%o', fileperms($dir)), -4), substr(sprintf('%o', fileperms("$dir/owner")), -4)], $label);
			same(null, thrown(function () use ($s) { $s->auth->logon($o); }), "$label again (not counted twice)");
		}
	}
	// owner file write failure aborts logon
	exec('rm -rf /gf/*.jwt');
	putenv('JWT_AGENT_MAX_PER_USER=1');
	$s = storage(JWT, ['storage_owner' => 'alice']);
	mkdir("$s->mountpoint.jwt/owner", 0700, true);
	same(StorageAuthException::class,
		thrown(function () use ($s) { $s->auth->logon($o); }), 'owner write failure');
	// concurrent logon waits for .jwt-agent-limit.lock and sees the updated count
	exec('rm -rf /gf/*.jwt /gf/.jwt-agent-limit.lock');
	putenv('JWT_AGENT_MAX_PER_USER=1');
	$s = storage(JWT, ['storage_owner' => 'alice']);
	$lock = fopen('/gf/.jwt-agent-limit.lock', 'c');
	same(true, $lock && flock($lock, LOCK_EX), 'test holds jwt-agent limit lock');
	$child_env = array_merge(getenv(), ['JWT_AGENT_MAX_PER_USER' => '1', 'UNIT_AGENT_CONCURRENT_CHILD' => '1']);
	$proc = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $child_env);
	same(true, is_resource($proc), 'child process started');
	usleep(200000);
	same(false, is_file("$s->mountpoint.jwt/owner"), 'child blocked while lock is held');
	mkdir('/gf/A_other.jwt', 0700, true);
	file_put_contents('/gf/A_other.jwt/owner', 'alice');
	flock($lock, LOCK_UN);
	fclose($lock);
	$err = trim((string)stream_get_contents($pipes[2]));
	$status = proc_close($proc);
	same(1, $status, "child rejected after lock release when limit is reached (stderr=$err)");
});

// ----------------------------------------------------- unmount and cleanup

test('UNIT-CLEAN-001', 'unmounting removes the files, and stops jwt-agent', function () {
	$log = new class { public $errors = []; public function debug($m) {} public function error($m) { $this->errors[] = $m; } };
	mkdir('/gf/A_x');
	mkdir('/gf/A_x.jwt');
	mkdir('/gf/A_xy');
	foreach (['A_x.jwt/token.jwt', 'A_x.jwt/owner', 'A_x.gfarm2.conf', 'A_xy.gfarm2.conf'] as $f) {
		touch("/gf/$f");
	}
	same(0, Gfarm::umount_static($log, '/gf/A_x'), 'status');
	same(['fusermount -u /gf/A_x', 'jwt-agent --stop'], called(), 'commands');
	same(['/gf/A_xy', '/gf/A_xy.gfarm2.conf'], glob('/gf/*'), 'files of the others are kept');
	same([], $log->errors, 'errors');
});

function configured(string $dir): StorageConfig {
	$c = new StorageConfig(['gfarm_dir' => $dir, 'user' => 'alice', 'password' => PASSWORD], 2, ['alice']);
	$c->backend = new Backend(new L10N(), new OCA\Files_External\Lib\Auth\Password\Password());
	$c->auth = (new Auth())->setScheme(SHARED);
	return $c;
}
function run_cleanup(array $configs): void {
	OC::$server->services[GlobalStoragesService::class]->configs = $configs;
	call(new MountpointsCleanup(new Clock()), 'run', null);
}
test('UNIT-CLEAN-002', 'leftover files are removed only when old and not configured', function () {
	$conf = storage()->mountpoint;
	$old = time() - 660;
	$cases = [
		// name, is a directory, mtime => kept
		["$conf.gfarm2.conf", false, $old, true], [$conf, true, $old, true],
		['/gf/S_old.gfarm2.conf', false, $old, false], ['/gf/S_new.gfarm2.conf', false, time() - 500, true],
		['/gf/S_old', true, $old, false], ['/gf/S_new', true, time() - 500, true],
	];
	foreach ($cases as [$f, $dir, $mtime]) {
		$dir ? mkdir($f) : touch($f);
		touch($f, $mtime);
	}
	mkdir('/gf/A_old.jwt');
	touch('/gf/A_old.jwt/token.jwt');
	touch('/gf/A_old.jwt', $old);
	mkdir('/gf/S_nested/sub', 0700, true);  // no recursion
	touch('/gf/S_nested', $old);
	touch('/gf/SUPPORT_AUTH_TYPE_GSI', $old);
	// a mount outside of the pool, and one unmounted by the job
	fake('mount', "gfarm2fs on /var/www/html/data type fuse.gfarm2fs (rw)\n"
		. "gfarm2fs on /gf/S_mounted type fuse.gfarm2fs (rw)\n");
	run_cleanup([configured('/home/alice')]);
	foreach ($cases as [$f, , , $kept]) {
		same($kept, file_exists($f), $f);
	}
	same(false, file_exists('/gf/A_old.jwt'), 'old .jwt');
	same(true, file_exists('/gf/S_nested/sub'), 'nested');
	same(true, file_exists('/gf/SUPPORT_AUTH_TYPE_GSI'), 'SUPPORT_AUTH_TYPE');
	same(1, count(preg_grep('/^jwt-agent --stop/', called())), 'jwt-agent is stopped');
	same(['fusermount -u /gf/S_mounted'], array_values(preg_grep('/^fusermount/', called())),
		'outside of the pool is not unmounted');
});
test('UNIT-CLEAN-003', 'only the mounts not configured are unmounted', function () {
	$conf = storage()->mountpoint;
	mkdir($conf);
	mkdir('/gf/S_removed');
	fake('mount', "gfarm2fs on $conf type fuse.gfarm2fs (rw)\n"
		. "gfarm2fs on /gf/S_removed type fuse.gfarm2fs (rw)\n"
		. "gfarm2fs on /gfx/S_other type fuse.gfarm2fs (rw)\n");
	$broken = configured('invalid');  // must not stop the job
	run_cleanup([$broken, configured('/home/alice')]);
	same(['fusermount -u /gf/S_removed'], array_values(preg_grep('/^fusermount/', called())), 'commands');
	same([true, false], [is_dir($conf), is_dir('/gf/S_removed')], 'directories');

	// when mount fails, leftover files must not be removed
	$old = time() - 660;
	touch('/gf/S_keep_on_mount_fail.gfarm2.conf', $old);
	fake('mount', '', 1);
	run_cleanup([configured('/home/alice')]);
	same(true, file_exists('/gf/S_keep_on_mount_fail.gfarm2.conf'), 'kept when mount fails');
});

echo "### app: $count tests\n";
exit(empty($GLOBALS['failed']) ? 0 : 1);
