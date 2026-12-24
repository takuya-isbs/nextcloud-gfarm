<?php
// Helper for test/regression.sh.  Runs inside the Nextcloud container as
// www-data: php storage-helper.php <command> [<mount id>] [<arg>]
declare(strict_types=1);

require '/var/www/html/lib/base.php';
\OC_App::loadApps();

use OCA\Files_external_gfarm\Storage\Gfarm;

$cmd = $argv[1] ?? '';
$id = isset($argv[2]) ? (int)$argv[2] : 0;

function storage_options(int $id, bool $mount): array {
	$svc = \OC::$server->get(\OCA\Files_External\Service\GlobalStoragesService::class);
	foreach ($svc->getStorageForAllUsers() as $config) {
		if ($config->getId() !== $id) {
			continue;
		}
		$config->getAuthMechanism()->manipulateStorageConfig($config);
		if (! $mount) {
			$config->setBackendOption('mount', false);
		}
		return $config->getBackendOptions();
	}
	fwrite(STDERR, "storage $id not found\n");
	exit(2);
}

$log = new class {
	public function debug($m) {}
	public function info($m) {}
	public function error($m) {}
};

switch ($cmd) {
case 'mountpoint':
	// mountpoint of the storage (without mounting)
	$s = new Gfarm(storage_options($id, false));
	echo $s->mountpoint, "\n";
	break;

case 'mount':
	$t0 = microtime(true);
	try {
		new Gfarm(storage_options($id, true));
		echo "OK";
	} catch (\Throwable $e) {
		echo get_class($e), ': ', $e->getMessage();
		// log it with the stack trace as Nextcloud does (to check that
		// the password is not logged)
		\OCP\Server::get(\Psr\Log\LoggerInterface::class)->error(
			'regression-test: ' . $e->getMessage(),
			['app' => 'files_external_gfarm', 'exception' => $e]);
	}
	printf(" (%.1fs)\n", microtime(true) - $t0);
	break;

case 'password_in_log':
	// number of lines of nextcloud.log (after line <arg>) containing the
	// password of the storage (the password is not printed)
	$password = storage_options($id, false)['password'] ?? '';
	$start = isset($argv[3]) ? (int)$argv[3] : 0;
	$needles = array_filter(array_unique([
		$password, trim(json_encode($password), '"')]), 'strlen');
	$n = 0;
	$i = 0;
	foreach (file('/var/log/nextcloud/nextcloud.log') ?: [] as $line) {
		if ($i++ < $start) {
			continue;
		}
		foreach ($needles as $needle) {
			if (str_contains($line, $needle)) {
				$n++;
				break;
			}
		}
	}
	echo $password === '' ? "NO_PASSWORD\n" : "$n\n";
	break;

case 'guard':
	// the storage must not be served when gfarm2fs is unmounted
	$s = new Gfarm(storage_options($id, true));
	$dh = $s->opendir('');
	if (is_resource($dh)) {
		closedir($dh);
	}
	exec('fusermount -u ' . escapeshellarg($s->mountpoint), $o, $rc);
	if ($rc !== 0) {
		echo "UNMOUNT_FAILED\n";
		break;
	}
	// Reset the cache of assertMounted() (5 seconds) instead of waiting,
	// so that other requests have no time to mount the storage again.
	$cache = new ReflectionProperty($s, 'mounted_checked_at');
	if (PHP_VERSION_ID < 80100) {  // no effect since 8.1, deprecated in 8.5
		$cache->setAccessible(true);
	}
	foreach (['file_exists', 'is_dir', 'opendir', 'stat'] as $m) {
		$cache->setValue($s, 0);
		try {
			$r = $s->$m('');
			if (is_resource($r)) {
				closedir($r);
			}
			echo "$m:NOT_GUARDED\n";
		} catch (\OCP\Files\StorageNotAvailableException $e) {
			echo "$m:GUARDED\n";
		}
	}
	break;

case 'umount_static':
	Gfarm::umount_static($log, $argv[3]);
	echo "done\n";
	break;

default:
	fwrite(STDERR, "unknown command: $cmd\n");
	exit(2);
}
