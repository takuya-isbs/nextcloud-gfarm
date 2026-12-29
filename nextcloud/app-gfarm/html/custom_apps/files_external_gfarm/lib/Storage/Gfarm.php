<?php
declare(strict_types=1);

namespace OCA\Files_external_gfarm\Storage;

use OC\Files\Storage\Common;
use OCP\Files\StorageAuthException;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCA\Files_External\Lib\StorageConfig;

use OCA\Files_external_gfarm\Auth\AuthMechanismGfarm;
use OCA\Files_external_gfarm\Auth\XOAuth2JWTAgent;
use OCA\Files_external_gfarm\Backend\Gfarm as BackendGfarm;

class Gfarm extends \OC\Files\Storage\Local {
	//const APP_NAME = 'files_external_gfarm';

	const GRID_PROXY_INFO = "/nc-gfarm/app-gfarm/bin/dummy-grid-proxy-info";
	const GFARM_MOUNT = "/nc-gfarm/gfarm-mount";
	const GFARM_UMOUNT = "fusermount -u";

	public const GFARM_MOUNTPOINT_POOL = "/gf/";

	private $enable_debug = false;  // true if NEXTCLOUD_GFARM_DEBUG=1

	public $id = NULL;
	public $auth = NULL;
	public $mount = NULL;
	public $mount_type = NULL;
	public $config = NULL;
	public $arguments = NULL;
	public $password = NULL;
	public $url = NULL;
	public $debug_traceid = NULL;
	public $nextcloud_user = NULL;
	public $storage_owner = NULL;
	public $user = NULL;
	public $gfarm_dir = NULL;
	public $secureconn = NULL;
	public $mountpoint = NULL;
	public $auth_scheme = NULL;

	private function log_prefix() {
		return "[" . $this->debug_traceid . "]{"
			. __CLASS__
			. ": access nextcloud_user=" . $this->nextcloud_user
			. ", storage_owner=" . $this->storage_owner
			. ", gfarm_user=" . $this->user
			. ", gfarm_dir=" . $this->gfarm_dir
			. ", secureconn=" . print_r($this->secureconn, true)
			. ", mountpoint=" . $this->mountpoint
			. ", auth_scheme=" . $this->auth_scheme
			. "} ";
	}

	// Mask the hash part of mountpoint names in a message for logs and
	// exceptions: "<METHOD>_<USER>_<BASENAME>_<HASH>" where HASH is 27
	// characters of base64 ('/' replaced by '-', no padding).  The first 6
	// characters are kept to distinguish mountpoints.  This also masks
	// file names derived from the mountpoint (e.g. "<mountpoint>.jwt").
	// SEE ALSO: mask_hash() in gfarm-mount
	public static function mask_hash($message) {
		return preg_replace('/_([A-Za-z0-9+\-]{6})[A-Za-z0-9+\-]{21}(?![A-Za-z0-9+\-])/',
							'_$1...', (string)$message);
	}

	public function debug($message) {
		if ($this->enable_debug) {
			syslog(LOG_DEBUG, self::mask_hash($this->log_prefix() . $message));
		}
	}

	public function info($message) {
		syslog(LOG_INFO, self::mask_hash($this->log_prefix() . $message));
	}

	public function error($message) {
		syslog(LOG_ERR, self::mask_hash($this->log_prefix() . $message));
	}

	private function exception_params() {
		return " {access nextcloud_user=" . $this->nextcloud_user
			. ", storage_owner=" . $this->storage_owner
			. ". gfarm_user=" . $this->user
			. ", gfarm_dir=" . $this->gfarm_dir
			. ", auth_scheme=" . $this->auth_scheme
			. "}";
	}

	public function invalid_arg_exception($message) {
		$this->error($message);  // print empty arguments
		return new \InvalidArgumentException(self::mask_hash($message));
	}

	public function auth_exception($message) {
		$this->error($message);
		return new StorageAuthException(self::mask_hash($message . $this->exception_params()));
	}

	public function stacktrace() {
		$backtrace = debug_backtrace(0, 0);
		foreach ($backtrace as $step) {
			if (isset($step['class'], $step['function'])) {
				$c = $step['class'];
				$f = $step['function'];
				syslog(LOG_DEBUG, ">> " . print_r($c, true) . " " . print_r($f, true));
			}
			else {
				syslog(LOG_DEBUG, ">> " . gettype($step));
			}
		}
	}

	private static function is_valid_param($param) {
		return !empty($param) && is_string($param);
	}

	// #[\SensitiveParameter] (PHP 8.2 or later): the arguments contain
	// the password (e.g. the passphrase of jwt-agent or the shared key),
	// and Nextcloud logs the arguments in the stack trace of an exception
	// (e.g. logon failed) in nextcloud.log.
	public function __construct(#[\SensitiveParameter] $arguments) {
		$this->config = \OC::$server->get(IConfig::class);
		$this->enable_debug = $this->config->getSystemValue('debug', false);
		if ($this->enable_debug) {
			//syslog(LOG_DEBUG, __CLASS__ . ": __construct()");
			//syslog(LOG_DEBUG, "!!!DANGER: Must be commented out!!! __construct: arguments: " . print_r($arguments, true));
		}

		if (! self::is_valid_param($arguments['gfarm_dir'] ?? null)) {
			throw $this->invalid_arg_exception('no Gfarm directory');
		}
		// SEC-2 (SEE ALSO: Backend\Gfarm::is_valid_gfarm_dir())
		if (! BackendGfarm::is_valid_gfarm_dir($arguments['gfarm_dir'])) {
			throw $this->invalid_arg_exception('Gfarm directory must be an absolute path without "," or "\\"');
		}
		if (! self::is_valid_param($arguments['password'] ?? null)) {
			throw $this->invalid_arg_exception('no password');
		}
		// SEE ALSO: Auth\AuthMechanismGfarm::is_valid_user()
		if (! AuthMechanismGfarm::is_valid_user($arguments['user'] ?? null)) {
			throw $this->invalid_arg_exception('invalid username (whitespace, "/" and control characters are not allowed)');
		}

		$this->debug_traceid = bin2hex(random_bytes(4));

		// false: not mount, to get informations only, to umount
		if (isset($arguments['manipulated']) && $arguments['manipulated']) {
			// NOTE: These values cannot be used for datadir.
			$this->mount_type = $arguments['mount_type'];
			$this->storage_owner = $arguments['storage_owner'];
			$mount = true;
		} else {
			$this->mount_type = null;
			$this->storage_owner = null;
			$mount = false;
		}
		if ($mount === true) {
			// set 'mount=false' in MountpointsCleanup.php
			if (isset($arguments['mount'])) {
				$mount = $arguments['mount'];
			}
		}
		$this->mount = $mount;

		// parameters ---------------------------------------
		$this->secureconn = true; // default
		if (isset($arguments['insecureconn'])) {
			if (BackendGfarm::is_insecureconn($arguments['insecureconn'])) {
				$this->secureconn = false;
			}
		}
		// Plaintext connections (sharedsecret, gsi_auth, sasl_auth) can be
		// allowed only by the administrator.
		if (! $this->secureconn && ! BackendGfarm::insecureconn_allowed()) {
			throw $this->invalid_arg_exception('insecure connection is not allowed by the administrator (GFARM_ALLOW_INSECURE_CONN)');
		}
		$this->gfarm_dir = $arguments['gfarm_dir'];
		$this->user = $arguments['user'];
		$this->password = $arguments['password'];
		if (isset($arguments['url'])) {
			$this->url = $arguments['url'];
		} else {
			$this->url = '';
		}
		// end of parameters --------------------------------

		$this->nextcloud_user = $this->getAccessUser();

		$this->arguments = $arguments;

		$this->auth_scheme = AuthMechanismGfarm::get_scheme($arguments);
		if ($this->auth_scheme === null) {
			throw $this->invalid_arg_exception("no auth_scheme");
		} elseif ($this->auth_scheme === AuthMechanismGfarm::SCHEME_GFARM_GSI_X509_PROXY) { // TODO
			throw $this->invalid_arg_exception("not implemented yet");
		}

		// GfarmAuth::create() uses GFARM_MOUNTPOINT_POOL
		//if (! file_exists(self::GFARM_MOUNTPOINT_POOL)) {
		//	throw $this->invalid_arg_exception("No GFARM_MOUNTPOINT_POOL: " . self::GFARM_MOUNTPOINT_POOL);
		//}
		$this->auth = GfarmAuth::create($this);  // may throw exception

		// mountpoint is not ready here
		$this->id_init();

		# NOTE: datadir is not used for getId() (overrided),
		# because getId() must be unique among all users.
		# To make mountpoint unique, mountpoint includes password as hash,
		# but password may not be passed to Storage\Gfarm.
		if (isset($this->password)) {
			$this->mountpoint = $this->mountpoint_init();
			if ($this->mountpoint === null) {
				throw $this->invalid_arg_exception('cannot create mountpoint');
			}
		} elseif ($mount) {
				throw $this->invalid_arg_exception('unexpected condition');
		} else {
			$this->mountpoint = "__DUMMY__";
		}

		$this->debug("Gfarm storage parameters are ready");

		if ($mount) {
			$this->mount_start();
		}

		# for Local.php
		$arguments['datadir'] = $this->mountpoint;
		parent::__construct($arguments);
		//$this->debug("__construct() done");
	}

	// public function __destruct() {
	// }

	private function getAccessUser() {
		return \OC_User::getUser();
	}

	private function secureconn_str() {
		if ($this->secureconn) {
			return "SEC";
		} else {
			return "INSEC";
		}
	}

	private function id_init() {
		// NOTE: password is not available for Id,
		// because password is not always given every time.
		$method = $this->auth->auth_method();
		$user = $this->auth->username();
		$gfarm_dir = $this->gfarm_dir;
		$secure = $this->secureconn_str();

		// DO NOT CHANGE
		$this->id = 'gfarm::' . sha1($method . $user . $gfarm_dir . $secure);
	}

	// https://github.com/nextcloud/server/blob/master/lib/private/Files/Storage/Local.php
	// override
	public function isLocal(): bool {
		return false;
	}

	// override
	public function getId(): string {
		return $this->id;
	}

	// https://github.com/nextcloud/server/blob/master/lib/private/Files/Storage/Common.php
	// override
	public function instanceOfStorage($class): bool {
		if (ltrim($class, '\\') === 'OC\Files\Storage\Local') {
			// to avoid calling rename() in moveFromStorage()
			// when a file is deleted.
			return false;
		}
		return parent::instanceOfStorage($class);
	}

	private function mountpoint_init() {
		// return "/gf/<METHOD>_<USER>_<BASENAME>_<HASH(base64)>"
		// id = id_init()
		// HASH = base64_encode(HMAC-SHA256(id+password+url, secret)[0:20])
		// (27 characters; see mask_hash())
		$method = $this->auth->auth_method();
		$user = $this->auth->username();
		$gfarm_dir = $this->gfarm_dir;
		//$secure = $this->secureconn_str();

		$password = $this->password;
		$id = $this->id;
		$url = $this->url;
		$hash_src =  $id . $password . $url;
		//$this->debug($hash_src);


		$pattern = '/[^\w\d]+/';
		$replacement = '';

		$user_mod = preg_replace($pattern, $replacement, $user);
		$user_mod = mb_strimwidth($user_mod, 0, 16, '..', 'utf8');

		$bn = basename($gfarm_dir);
		$bn = preg_replace($pattern, $replacement, $bn);
		$bn = mb_strimwidth($bn, 0, 16, '..', 'utf8');

		// Keyed hash (HMAC) with the per-instance secret instead of a plain
		// unsalted hash of the password: the mountpoint name is visible in
		// logs, ps and mount. 20 bytes = the same length as sha1.
		$secret = (string)$this->config->getSystemValue('secret', '');
		if ($secret === '') {
			// instanceid is not secret: do not fall back to it
			throw new \OCP\Files\StorageNotAvailableException(
				'secret is not set in config.php');
		}
		// base64 for filename
		$hash_str = base64_encode(substr(hash_hmac('sha256', $hash_src, $secret, true), 0, 20));
		$hash_str = str_replace('/', '-', $hash_str);
		$hash_str = str_replace('=', '', $hash_str);

		$mountpoint = self::GFARM_MOUNTPOINT_POOL . '/' . $method . '_' . $user_mod . '_' .  $bn . '_' . $hash_str;
		$mountpoint = str_replace('//', '/', $mountpoint);
		$recursive = false;
		if ($this->mount && !file_exists($mountpoint)) {
			try {
				@mkdir($mountpoint, 0700, $recursive);
			} catch (\Error $e) {
			}
			if (! file_exists($mountpoint)) {
				return null;
			}
		}
		return $mountpoint;
	}

	private function mount_start() {
		$output = '';

		// authenticated() (CHECK_AUTH) and gfarm_check_mount() (CHECK_MOUNT)
		// in one gfarm-mount process: this is called on every request.
		$status = $this->gfarm_check_auth_mount($output);
		$this->debug("gfarm_check_auth_mount() status=" . $status . " output=" . $output);
		if ($status === self::CHECK_AUTH_MOUNT_OK) { // shortcut
			// already mounted
			return;
		}
		$auth_ok = ($status === self::CHECK_AUTH_MOUNT_NOT_MOUNTED);

		$conf_init = false;
		if (! $this->auth->conf_ready()) {
			if (! $this->auth->conf_init()) {
				throw $this->auth_exception("cannot create files for authentication");
			}
			$conf_init = true;
		}
		if (! $auth_ok) {
			if (! $conf_init) {
				if (! $this->auth->conf_init()) { // reset
					$this->gfarm_umount();
					throw $this->auth_exception("cannot recreate files for authentication");
				}
			}
			if (! $this->auth->logon($output)) {
				$this->gfarm_umount();
				throw $this->auth_exception("logon failed: " . $output);
			}
			if (! $this->auth->authenticated($output)) {
				$this->gfarm_umount();
				throw $this->auth_exception("authentication failed: " . $output);
			}
		}

		$remount = true;  // remount anytime
		if (! $this->gfarm_mount($remount, $output)) {
			$this->gfarm_umount();
			throw $this->auth_exception("gfarm mount failed: " . $output);
		}
	}

	// Timeout of external commands in seconds (GFARM_MOUNT_TIMEOUT, 0:
	// no timeout): gfarm-mount, jwt-agent, myproxy-logon and gfstatus.
	// They may hang (e.g. gfsched or gfarm2fs when a Gfarm server does
	// not respond, or jwt-agent when a jwt-server does not respond), and
	// then the request (e.g. login) hangs until the reverse proxy times
	// out.
	public const GFARM_MOUNT_TIMEOUT_DEFAULT = 60;
	// exit status of timeout(1): timed out, or killed by -k
	private const TIMEOUT_EXIT_STATUS = array(124, 137);

	public static function command_timeout(): int {
		$t = getenv('GFARM_MOUNT_TIMEOUT');
		if ($t === false || trim($t) === '') {
			return self::GFARM_MOUNT_TIMEOUT_DEFAULT;
		}
		return max(0, (int)$t);
	}

	// Run $command with timeout(1).  timeout(1) runs the command in a
	// new process group and sends the signal to the whole group, so
	// background processes started by the command (e.g. jwt-agent-core)
	// are also killed when it times out.
	public static function with_timeout($command, $timeout) {
		if ($timeout <= 0) {
			return $command;
		}
		// -k: SIGKILL if the command does not exit 10 seconds after SIGTERM
		return 'timeout -k 10 ' . (int)$timeout . ' ' . $command;
	}

	public static function is_timeout($retval, $timeout): bool {
		return $timeout > 0
			&& in_array($retval, self::TIMEOUT_EXIT_STATUS, true);
	}

	// throws StorageNotAvailableException (temporary failure, not an
	// authentication error)
	public function timeout_exception($name, $timeout) {
		$message = $name . ' timed out after ' . $timeout
			. ' seconds (GFARM_MOUNT_TIMEOUT)';
		$this->error($message);
		return new \OCP\Files\StorageNotAvailableException($message);
	}

	private function mount_common($mode, &$output) {
		return $this->mount_common_status($mode, $output) === 0;
	}

	// returns the exit status of gfarm-mount
	private function mount_common_status($mode, &$output): int {
		$timeout = self::command_timeout();
		$command = self::GFARM_MOUNT
				   . " "
				   . $mode
				   . " "
				   . escapeshellarg($this->gfarm_dir)
				   . " "
				   . escapeshellarg($this->mountpoint)
				   . " "
				   . escapeshellarg($this->auth->type)
				   . " "
				   . escapeshellarg($this->auth->gfarm_conf())
				   . " "
				   . escapeshellarg($this->auth->x509_proxy_cert())
				   . " "
				   . escapeshellarg($this->auth->jwt_user_path())
				   . " "
				   . escapeshellarg($this->debug_traceid)
				   ;
		$command = self::with_timeout($command, $timeout);
		$output = null;
		$retval = null;
		$lines = null;
		exec($command, $lines, $retval);
		$output = implode("\n", $lines);
		#$this->debug("command output=" . $output);
		if (self::is_timeout($retval, $timeout)) {
			throw $this->timeout_exception('gfarm-mount ' . $mode, $timeout);
		}
		return (int)$retval;
	}

	public function gfarm_check_mount(&$output) {
		//$this->debug("gfarm_check_mount");
		return $this->mount_common("CHECK_MOUNT", $output);
	}

	public function gfarm_check_auth(&$output) {
		//$this->debug("gfarm_check_auth");
		return $this->mount_common("CHECK_AUTH", $output);
	}

	// exit status of "gfarm-mount CHECK_AUTH_MOUNT"
	// (SEE ALSO: gfarm-mount)
	public const CHECK_AUTH_MOUNT_OK = 0;           // authenticated and mounted
	public const CHECK_AUTH_MOUNT_NOT_MOUNTED = 1;  // authenticated, not mounted
	public const CHECK_AUTH_MOUNT_AUTH_FAILED = 2;  // not authenticated

	public function gfarm_check_auth_mount(&$output): int {
		return $this->mount_common_status("CHECK_AUTH_MOUNT", $output);
	}

	public function gfarm_mount($remount, &$output) {
		$mode = $remount ? "REMOUNT" : "MOUNT";
		return $this->mount_common($mode, $output);
	}

	// for Cron/MountpointsCleanup.php
	public static function umount_static($logobj, $mountpoint) {
		$logobj->debug("umount_static start: ". $mountpoint);
		$command = self::GFARM_UMOUNT . " " . escapeshellarg($mountpoint);
		$output = null;
		$retval = null;
		exec($command, $output, $retval);

		@GfarmAuthXOAuth2JWTAgent::jwt_agent_stop($logobj, $mountpoint);
		foreach (glob($mountpoint . '.*/*') as $filename) {
			try {
				@unlink($filename);
			} catch (\Error $e) {
				// ignore
			}
		}
		foreach (glob($mountpoint . '.*') as $filename) {
			try {
				if (is_dir($filename)) {
					@rmdir($filename);
				} else {
					@unlink($filename);
				}
			} catch (\Error $e) {
				// ignore
			}
		}
		$retry_max = 10;
		for ($i = 0; $i < $retry_max; $i++) {
			try {
				if (@rmdir($mountpoint)) {
					break;
				}
			} catch (\Error $e) {
				// ignore
			}
			sleep(1);
		}
		return $retval;
	}

	public function gfarm_umount() {
		$retval = self::umount_static($this, $this->mountpoint);
		if ($retval === 0) {
				$this->debug("gfarm_umount done");
		} else {
				$this->error("gfarm_umount failed (or not mounted)");
		}
	}

	// Mount-existence guard.
	// This class extends Local and its datadir is the gfarm2fs mountpoint.
	// If gfarm2fs is not mounted, the empty mountpoint directory would be
	// served as a valid empty storage, and Nextcloud would delete the
	// filecache recursively, and then the shares (including public links)
	// on it.  To avoid this, the main entry points check that the
	// mountpoint is really mounted (st_dev differs from the parent
	// directory; local stat only, no Gfarm access) and throw
	// StorageNotAvailableException otherwise.  Nextcloud treats it as a
	// temporary failure and recovers when the mount comes back.
	private $mounted_checked_at = 0;

	private function assertMounted(): void {
		if ($this->mountpoint === null || $this->mountpoint === "__DUMMY__") {
			return;
		}
		$now = time();
		if (($now - $this->mounted_checked_at) < 5) { // cache for 5 seconds
			return;
		}
		$st_mp = @stat($this->mountpoint);
		$st_parent = @stat(dirname($this->mountpoint));
		if ($st_mp === false || $st_parent === false
			|| $st_mp['dev'] === $st_parent['dev']) {
			$this->error("assertMounted: not mounted: " . $this->mountpoint);
			throw new \OCP\Files\StorageNotAvailableException(
				self::mask_hash('Gfarm mountpoint is not mounted: ' . $this->mountpoint));
		}
		$this->mounted_checked_at = $now;
	}

	// overrides
	// NOTE: parameters are untyped to be compatible with both old
	// (untyped) and new (typed, NC31 or later) OC\Files\Storage\Local.
	public function opendir($path) {
		$this->assertMounted();
		return parent::opendir($path);
	}

	public function getMetaData($path): ?array {
		$this->assertMounted();
		return parent::getMetaData($path);
	}

	public function fopen($path, $mode) {
		$this->assertMounted();
		return parent::fopen($path, $mode);
	}

	public function mkdir($path): bool {
		$this->assertMounted();
		return parent::mkdir($path);
	}

	public function touch($path, $mtime = null): bool {
		$this->assertMounted();
		return parent::touch($path, $mtime);
	}

	public function file_exists($path): bool {
		$this->assertMounted();
		return parent::file_exists($path);
	}

	public function is_dir($path): bool {
		$this->assertMounted();
		return parent::is_dir($path);
	}

	// override
	public function stat($path): array|false {
		//$this->debug("stat(" . $path . ")");
		$this->assertMounted();
		return parent::stat($path);
	}

	public function rmdir($path): bool {
		$this->assertMounted();
		return parent::rmdir($path);
	}

	public function is_file($path): bool {
		$this->assertMounted();
		return parent::is_file($path);
	}

	public function filetype($path): string|false {
		$this->assertMounted();
		return parent::filetype($path);
	}

	public function filesize($path): int|float|false {
		$this->assertMounted();
		return parent::filesize($path);
	}

	public function filemtime($path): int|false {
		$this->assertMounted();
		return parent::filemtime($path);
	}

	public function file_get_contents($path): string|false {
		$this->assertMounted();
		return parent::file_get_contents($path);
	}

	public function file_put_contents($path, $data): int|float|false {
		$this->assertMounted();
		return parent::file_put_contents($path, $data);
	}

	public function unlink($path): bool {
		$this->assertMounted();
		return parent::unlink($path);
	}

	public function rename($path1, $path2): bool {
		$this->assertMounted();
		return parent::rename($path1, $path2);
	}

	public function copy($path1, $path2): bool {
		$this->assertMounted();
		return parent::copy($path1, $path2);
	}

	public function writeStream($path, $stream, $size = null): int {
		$this->assertMounted();
		return parent::writeStream($path, $stream, $size);
	}
}

abstract class GfarmAuth {
	public const LOCAL_USER = "www-data";
	public $type = NULL;
	public $gf = NULL;
	public $method = NULL;

	// NOTE: $this->gf->mountpoint is not used yet
	public static function create($gfarm) {
		$auth_scheme = $gfarm->auth_scheme;
		if ($auth_scheme
			=== AuthMechanismGfarm::SCHEME_GFARM_SHARED_KEY) {
			return new GfarmAuthGfarmSharedKey($gfarm);
		} elseif ($auth_scheme
				  === AuthMechanismGfarm::SCHEME_GFARM_GSI_MYPROXY) {
			return new GfarmAuthGsiMyProxy($gfarm);
		} elseif ($auth_scheme
				  === AuthMechanismGfarm::SCHEME_GFARM_XOAUTH2_JWTAGENT) {
			return new GfarmAuthXOAuth2JWTAgent($gfarm);
		} elseif ($auth_scheme
				  === AuthMechanismGfarm::SCHEME_GFARM_GSI_X509_PROXY) {
			//$this->auth = new GfarmAuthGsiX509PrivateKey($this); //TODO
			throw $gfarm->invalid_arg_exception("not implemented yet");
		}
		throw $gfarm->invalid_arg_exception("unknown auth_scheme: " . $auth_scheme);
	}

	protected function init(Gfarm $gf, $type) {
		$this->type = $type;  # SEE ALSO: GFARM_MOUNT script
		$this->gf = $gf;
	}

	// for __construct()
	protected function method_select($secure, $insecure) {
		if ($this->gf->secureconn) {
			$this->method = $secure;
		} else {
			$this->method = $insecure;
		}
	}

	public function auth_method() {
		return $this->method;
	}

	public function username() {
		return $this->gf->user;
	}

	// The followings MUST be called after $gf->mountpoint_init()
	// return array(funcname, secure, insecure)
	abstract public function conf_init();

	abstract public function conf_ready();
	abstract public function authenticated(&$output);
	abstract public function logon(&$output);

	public $gfconf = null;

	public function gfarm_conf() {
		if (!isset($this->gfconf)) {
			$this->gfconf = $this->gf->mountpoint . ".gfarm2.conf";
		}
		return $this->gfconf;
	}

	public function x509_proxy_cert() {
		return "/dev/null";
	}

	public function jwt_user_path() {
		return "/dev/null";
	}

	protected function file_put($filename, #[\SensitiveParameter] $content) {
		if (! file_exists($filename)) {
			touch($filename);
		}
		if (! chmod($filename, 0600)) {
			return false;
		}
		return file_put_contents($filename, $content, LOCK_EX);
	}

	# "client auth ..." from gfstatus
	private const SUPPORT_AUTH_TYPE_GSI = 'gsi';
	private const SUPPORT_AUTH_TYPE_TLS = 'tls';
	private const SUPPORT_AUTH_TYPE_KERBEROS = 'kerberos';
	private const SUPPORT_AUTH_TYPE_SASL = 'sasl';

	// type => filename (GFARM_MOUNTPOINT_POOL/type)
	private const SUPPORT_AUTH = array(
		GfarmAuth::SUPPORT_AUTH_TYPE_GSI => 'SUPPORT_AUTH_TYPE_GSI',
		GfarmAuth::SUPPORT_AUTH_TYPE_TLS => 'SUPPORT_AUTH_TYPE_TLS',
		GfarmAuth::SUPPORT_AUTH_TYPE_KERBEROS => 'SUPPORT_AUTH_TYPE_KERBEROS',
		GfarmAuth::SUPPORT_AUTH_TYPE_SASL => 'SUPPORT_AUTH_TYPE_SASL',
		);

	private function support_auth_common($type) {
		$filename = self::SUPPORT_AUTH[$type];
		$filepath = $this->gf::GFARM_MOUNTPOINT_POOL . $filename;
		if (file_exists($filepath)) {  // initialized
			$flag = trim(file_get_contents($filepath));
			return ($flag === "1");
		}

		// initializing

		$timeout = Gfarm::command_timeout();
		$command = Gfarm::with_timeout('gfstatus -S', $timeout) . ' 2> /dev/null';
		exec($command, $lines, $retval);
		if (Gfarm::is_timeout($retval, $timeout)) {
			// do not fall back to Gfarm 2.7 (and do not save the result)
			throw $this->gf->timeout_exception('gfstatus -S', $timeout);
		}
		if ($retval === 0) {
			// Gfarm version 2.8 or later
		} else {
			// Gfarm version 2.7
			$output_str = <<<EOF
client auth gsi     : available
client auth tls     : not available
client auth kerberos: not available
client auth sasl    : not available
EOF;
			$lines = explode("\n",
					 str_replace(array("\r\n", "\r", "\n"), "\n",
								 $output_str));
		}

		// Do not save the result when gfstatus -S failed: it may be a
		// temporary failure on Gfarm 2.8 or later.
		$persist = ($retval === 0);
		$result = false;
		foreach (array_keys(self::SUPPORT_AUTH) as $t) {
			$tmp = $this->support_auth_init($lines, $t, $persist);
			if ($type === $t) {
				$result = $tmp;
			}
		}
		return $result;
	}

	private function support_auth_init($gfstatus_lines, $type, $persist = true) {
		$filename = self::SUPPORT_AUTH[$type];
		$filepath = $this->gf::GFARM_MOUNTPOINT_POOL . $filename;
		foreach ($gfstatus_lines as $line) {
			if (preg_match('/^client auth ' . $type . '/', $line)
				&& preg_match('/: available/', $line)) {
				if ($persist) {
					if (@file_put_contents($filepath, "1", LOCK_EX) === false) {
						$this->gf->error('cannot write ' . $filepath);
					}
				}
				return true;
			}
		}
		if ($persist) {
			if (@file_put_contents($filepath, "0", LOCK_EX) === false) {
				$this->gf->error('cannot write ' . $filepath);
			}
		}
		return false;
	}

	protected function support_auth_gsi() {
		return $this->support_auth_common(self::SUPPORT_AUTH_TYPE_GSI);
	}

	protected function support_auth_tls() {
		return $this->support_auth_common(self::SUPPORT_AUTH_TYPE_TLS);
	}

	protected function support_auth_kerberos() {
		return $this->support_auth_common(self::SUPPORT_AUTH_TYPE_KERBEROS);
	}

	protected function support_auth_sasl() {
		return $this->support_auth_common(self::SUPPORT_AUTH_TYPE_SASL);
	}

	public const METHOD_SHARED     = 's';
	public const METHOD_TLS_SHARED = 'S';
	public const METHOD_TLS_CLIENT = 'T';
	public const METHOD_GSI_AUTH   = 'g';
	public const METHOD_GSI        = 'G';
	public const METHOD_KRB_AUTH   = 'k';
	public const METHOD_KRB        = 'K';
	public const METHOD_SASL_AUTH  = 'a';
	public const METHOD_SASL       = 'A';

	private function enabled($a, $b) {
		return ($a === $b) ? "enable" : "disable";
	}

	protected function auth_conf() {
		$method = $this->method;
		$enable_s = $this->enabled($method, self::METHOD_SHARED);
		$enable_S = $this->enabled($method, self::METHOD_TLS_SHARED);
		$enable_T = $this->enabled($method, self::METHOD_TLS_CLIENT);
		$enable_g = $this->enabled($method, self::METHOD_GSI_AUTH);
		$enable_G = $this->enabled($method, self::METHOD_GSI);
		$enable_k = $this->enabled($method, self::METHOD_KRB_AUTH);
		$enable_K = $this->enabled($method, self::METHOD_KRB);
		$enable_a = $this->enabled($method, self::METHOD_SASL_AUTH);
		$enable_A = $this->enabled($method, self::METHOD_SASL);

		$delete_tls = "";
		$delete_gsi = "";
		$delete_kerberos = "";
		$delete_sasl = "";

		# not supported
		if (! $this->support_auth_tls()) {
			$delete_tls = "# ";
		}
		if (! $this->support_auth_gsi()) {
			$delete_gsi = "# ";
		}
		if (! $this->support_auth_kerberos()) {
			$delete_kerberos = "# ";
		}
		if (! $this->support_auth_sasl()) {
			$delete_sasl = "# ";
		}

		$conf_str = <<<EOF
auth {$enable_s} sharedsecret *
{$delete_tls}auth {$enable_S} tls_sharedsecret *
{$delete_tls}auth {$enable_T} tls_client_certificate *
{$delete_gsi}auth {$enable_g} gsi_auth *
{$delete_gsi}auth {$enable_G} gsi *
{$delete_kerberos}auth {$enable_k} kerberos_auth *
{$delete_kerberos}auth {$enable_K} kerberos *
{$delete_sasl}auth {$enable_a} sasl_auth *
{$delete_sasl}auth {$enable_A} sasl *

EOF;
		return $conf_str;
	}

	// $name: command name for the timeout message
	protected function run_command_with_password($name, $command, #[\SensitiveParameter] $password, $env, &$stdout, &$stderr) {
		$timeout = Gfarm::command_timeout();
		$command = Gfarm::with_timeout($command, $timeout);
		$this->gf->debug($command);
		if ($stdout !== null) {  // use stdout or stderr
			$descriptorspec = array(
				0 => array("pipe", "r"),
				1 => array("pipe", "w"),
				2 => array("file", "/dev/null", "w"),
				);
			$stderr = null;
		} else {  // stderr
			$descriptorspec = array(
				0 => array("pipe", "r"),
				#1 => array("pipe", "w"),
				#2 => array("file", "/tmp/nextcloud-gfarm-debug.txt", "a"),
				1 => array("file", "/dev/null", "w"),
				2 => array("pipe", "w"),
				);
			$stdout = null;
		}
		$cwd = '/';
		if ($env === null) {
			$env = array();
		}
		if (!isset($env['PATH'])) {
			// timeout(1) searches the command in PATH (without PATH:
			// /bin:/usr/bin only, and jwt-agent is in /usr/local/bin)
			$env['PATH'] = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
		}
		$process = proc_open($command, $descriptorspec, $pipes, $cwd, $env);
		$retval = null;
		if (is_resource($process)) {
			fwrite($pipes[0], "$password\n");
			fclose($pipes[0]);
			$output = "";
			if ($stdout !== null) {
				$stdout = stream_get_contents($pipes[1]);
				$output = $stdout;
			}
			if ($stderr !== null) {
				$stderr = stream_get_contents($pipes[2]);
				$output = $stderr;
			}
			if (isset($pipes[1])) {
				fclose($pipes[1]);
			}
			if (isset($pipes[2])) {
				fclose($pipes[2]);
			}
			$retval = proc_close($process);
			$this->gf->debug("retval=$retval" . ", output=" . $output);
			if (Gfarm::is_timeout($retval, $timeout)) {
				throw $this->gf->timeout_exception($name, $timeout);
			}
		}
		if ($retval === 0) {
			$this->gf->debug("true");
			return true;
		} else {
			$this->gf->debug("false");
			return false;
		}
	}

	// not used
	protected function unlink($filename) {
		if(is_file($filename) && @unlink($filename)){
			return 0;
		} else if (is_file($filename)) {
			// cannot unlink
			return 1;
		} else {
			// not exist
			return 2;
		}
	}

	// not used
	protected function delall($filename) {
		if (is_dir($filename) && !is_link($filename)) {
			$entries = scandir($filename);
			foreach ($entries as $ent) {
				if ($ent != "." && $ent != "..") {
					if (is_dir($filename . "/" . $ent)
						&& !is_link($filename . "/" . $ent)) {
						$this->delall($filename . "/" . $ent);
					} else {
						$this->unlink($filename . "/" . $ent);
					}
				}
			}
			@rmdir($filename);
		} else {
			$this->unlink($filename);
		}
	}
}

class GfarmAuthGfarmSharedKey extends GfarmAuth {
	public const TYPE = "sharedsecret";
	public $usermap = null;
	public $shared_key = null;

	public function __construct(Gfarm $gf) {
		$this->init($gf, self::TYPE);
		if ($gf->secureconn && ! $this->support_auth_tls()) {
			throw $gf->auth_exception("TLS secure connection for Gfarm shared key is not supported");
		}
		$this->method_select(self::METHOD_TLS_SHARED, self::METHOD_SHARED);
	}

	private function gfarm_usermap() {
		if (!isset($this->usermap)) {
			$this->usermap = $this->gf->mountpoint . ".gfarm_usermap";
		}
		return $this->usermap;
	}

	private function gfarm_shared_key() {
		if (!isset($this->shared_key)) {
			$this->shared_key = $this->gf->mountpoint . ".gfarm_shared_key";
		}
		return $this->shared_key;
	}

	public function conf_init() {
		$conf_str = <<<EOF
shared_key_file   "{$this->gfarm_shared_key()}"
local_user_map    "{$this->gfarm_usermap()}"

EOF;
		$conf_str = $conf_str . $this->auth_conf();
		$gfarm_user = $this->gf->user;
		$local_user = self::LOCAL_USER;
		$usermap_str = <<<EOF
$gfarm_user $local_user

EOF;

		// overwrite
		if (! $this->file_put($this->gfarm_conf(), $conf_str)) {
			return false;
		}
		if (! $this->file_put($this->gfarm_usermap(), $usermap_str)) {
			return false;
		}
		if (! $this->file_put($this->gfarm_shared_key(), $this->gf->password . "\n")) {
			return false;
		}
		return true;
	}

	public function conf_ready() {
		return (file_exists($this->gfarm_conf())
				&& file_exists($this->gfarm_usermap())
				&& !file_exists($this->gfarm_shared_key()));
	}

	public function authenticated(&$output) {
		return $this->gf->gfarm_check_auth($output);
	}

	public function logon(&$output) {
		return true;
	}
}

class GfarmAuthGsiMyProxy extends GfarmAuth {
	public const TYPE = "myproxy";
	//public const MYPROXY_LOGON = "/nc-gfarm/dummy-myproxy-logon"; // for dev
	public const MYPROXY_LOGON = "/nc-gfarm/myproxy-logon";
	public $_x509proxy = null;

	public function __construct(Gfarm $gf) {
		$this->init($gf, self::TYPE);
		if (! $this->support_auth_gsi()) {
			throw $gf->auth_exception("GSI authentication is not supported");
		}
		$this->method_select(self::METHOD_GSI, self::METHOD_GSI_AUTH);
	}

	public function conf_init() {
		$conf_str = $this->auth_conf();

		// overwrite
		return $this->file_put($this->gfarm_conf(), $conf_str);
	}

	public function conf_ready() {
		return (file_exists($this->gfarm_conf())
				&& file_exists($this->x509_proxy_cert()));
	}

	public function authenticated(&$output) {
		return $this->gf->gfarm_check_auth($output);
	}

	public function x509_proxy_cert() {
		if (!isset($this->_x509proxy)) {
			$this->_x509proxy = $this->gf->mountpoint . ".x509_proxy_cert";
		}
		return $this->_x509proxy;
	}

	public function logon(&$output) {
		// myproxy-logon
		$user = $this->gf->user;
		$proxy = $this->x509_proxy_cert();
		$password = $this->gf->password;

		$command = self::MYPROXY_LOGON
				   . " " . escapeshellarg($user)
				   . " " . escapeshellarg($proxy);
		$env = null;
		$stdout = null;
		return $this->run_command_with_password('myproxy-logon', $command, $password, $env, $stdout, $output);
	}
}

class GfarmAuthXOAuth2JWTAgent extends GfarmAuth {
	public const TYPE = "jwt-agent";
	public const JWT_AGENT = "jwt-agent";
	public const TOKEN_FILE = ".jwt/token.jwt";
	public $_jwt_user_path = null;

	public function __construct(Gfarm $gf) {
		$this->init($gf, self::TYPE);
		if (! $this->support_auth_sasl()) {
			throw $gf->auth_exception("SASL authentication is not supported");
		}
		$this->method_select(self::METHOD_SASL, self::METHOD_SASL_AUTH);
	}

	public function conf_init() {
		$conf_str = <<<EOF
sasl_mechanisms   XOAUTH2

EOF;
		$conf_str = $conf_str . $this->auth_conf();
		// overwrite
		return $this->file_put($this->gfarm_conf(), $conf_str);
	}

	public function conf_ready() {
		return file_exists($this->gfarm_conf());
	}

	public function authenticated(&$output) {
		return $this->gf->gfarm_check_auth($output);
	}

	// SEE ALSO: Auth\XOAuth2JWTAgent::resolve_jwt_server_url()
	private function allowed_jwt_server_url($url) {
		if (count(XOAuth2JWTAgent::allowed_jwt_server_urls()) === 0) {
			throw $this->gf->auth_exception(
				'XOAUTH2+jwt-agent is disabled: jwt-server URL is not configured by the administrator (JWT_SERVER_URLS)');
		}
		$resolved = XOAuth2JWTAgent::resolve_jwt_server_url($url);
		if ($resolved === null) {
			throw $this->gf->auth_exception('jwt-server URL is not allowed by the administrator');
		}
		return $resolved;
	}

	// Limit the number of jwt-agent processes per Nextcloud user
	// (personal storages only; JWT_AGENT_MAX_PER_USER, 0: unlimited).
	// The owner is recorded in <mountpoint>.jwt/owner, which is removed
	// with the other files of the mountpoint when it is unmounted or
	// cleaned up (MountpointsCleanup).
	public const OWNER_FILE = "owner";
	public const JWT_AGENT_MAX_PER_USER_DEFAULT = 5;

	private function check_jwt_agent_limit() {
		$owner = $this->gf->storage_owner;
		if ($owner === null || $owner === ''
			|| $owner === AuthMechanismGfarm::ADMIN_NAME) {
			return;
		}
		$max = getenv('JWT_AGENT_MAX_PER_USER');
		if ($max === false || trim($max) === '') {
			$max = self::JWT_AGENT_MAX_PER_USER_DEFAULT;
		} else {
			$max = (int)$max;
		}
		$my_dir = dirname($this->jwt_user_path());
		$lock_path = Gfarm::GFARM_MOUNTPOINT_POOL . '.jwt-agent-limit.lock';
		$lock_fp = @fopen($lock_path, 'c');
		if ($lock_fp === false) {
			throw $this->gf->auth_exception('cannot open lock file for JWT_AGENT_MAX_PER_USER');
		}
		@chmod($lock_path, 0600);
		if (! flock($lock_fp, LOCK_EX)) {
			fclose($lock_fp);
			throw $this->gf->auth_exception('cannot lock file for JWT_AGENT_MAX_PER_USER');
		}
		try {
			if ($max > 0) {
				$count = 0;
				$dirs = glob(Gfarm::GFARM_MOUNTPOINT_POOL . '*.jwt', GLOB_ONLYDIR);
				foreach (($dirs ?: array()) as $dir) {
					if ($dir === $my_dir) {
						continue;
					}
					$f = $dir . '/' . self::OWNER_FILE;
					if (is_file($f) && trim((string)@file_get_contents($f)) === $owner) {
						$count++;
					}
				}
				if ($count >= $max) {
					throw $this->gf->auth_exception(
						'too many XOAUTH2+jwt-agent storages for this user (JWT_AGENT_MAX_PER_USER=' . $max . ')');
				}
			}
			if (! is_dir($my_dir) && ! @mkdir($my_dir, 0700) && ! is_dir($my_dir)) {
				throw $this->gf->auth_exception('cannot create directory for JWT_AGENT_MAX_PER_USER');
			}
			$owner_file = $my_dir . '/' . self::OWNER_FILE;
			if (@file_put_contents($owner_file, $owner, LOCK_EX) === false) {
				throw $this->gf->auth_exception('cannot write owner file for JWT_AGENT_MAX_PER_USER');
			}
			@chmod($owner_file, 0600);
		} finally {
			flock($lock_fp, LOCK_UN);
			fclose($lock_fp);
		}
	}

	public function logon(&$output) {
		$url = $this->allowed_jwt_server_url($this->gf->url);
		$this->check_jwt_agent_limit();
		$user = $this->gf->user;
		$passphrase = $this->gf->password;
		$command = self::JWT_AGENT
				   . " -s " . escapeshellarg($url)
				   . " -l " . escapeshellarg($user);
		$timeout = Gfarm::command_timeout();
		if ($timeout > 0) {
			// jwt-agent leaves jwt-agent-core running when its own
			// timeout (-t) expires.  Make it longer than timeout(1),
			// which kills jwt-agent-core too.
			$command .= " -t " . ($timeout + 30);
		}
		$env = array('JWT_USER_PATH' => $this->jwt_user_path());

		$output = "";
		// cannot get the stderr of jwt-agent (freeze if trying to get output)
		$stdout = null;
		$stderr = null;
		return $this->run_command_with_password('jwt-agent', $command, $passphrase, $env, $stdout, $stderr);
	}

	public function jwt_user_path() {
		if (!isset($this->_jwt_user_path)) {
			$this->_jwt_user_path = $this->gf->mountpoint . self::TOKEN_FILE;
		}
		return $this->_jwt_user_path;
	}

	public static function jwt_agent_stop($logobj, $mountpoint) {
		$token_file = $mountpoint . self::TOKEN_FILE;
		if (is_file($token_file)) {
			$timeout = Gfarm::command_timeout();
			$stop = 'JWT_USER_PATH=' . escapeshellarg($token_file) . ' '
				. Gfarm::with_timeout(self::JWT_AGENT . ' --stop', $timeout);
			$output = null;
			exec($stop, $output, $retval);
			if ($retval !== 0) {
				$status = 'JWT_USER_PATH=' . escapeshellarg($token_file) . ' '
					. Gfarm::with_timeout(self::JWT_AGENT . ' --status', $timeout);
				$output = null;
				exec($status, $output, $retval);
				if ($retval === 0) {
					$logobj->error('could not stop jwt-agent for '. $token_file);
				}
			}
		}
	}
}

// TODO GfarmAuthGsiX509PrivateKey
	//$this->gf->arguments['private_key'];
	//$mp . ".x509_private_key";
