<?php

declare(strict_types=1);

namespace OCA\Files_external_gfarm\Cron;

use Exception;
use Throwable;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;

use OCA\Files_external_gfarm\Backend;
use OCA\Files_external_gfarm\Storage;

// clean unused mountpoints
class MountpointsCleanup extends TimedJob {
	private $config;
	private $enable_debug = false;

	public function __construct(ITimeFactory $time) {
		parent::__construct($time);
		$this->config = \OC::$server->get(IConfig::class);
		$this->enable_debug = $this->config->getSystemValue('debug', false);

		// sec.
		$this->setInterval(60);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	private function is_subdir($dir, $subdir) {
		if (! is_string($dir) || $dir === '') {
			return false;
		}
		$prefix = rtrim($dir, '/') . '/';
		return str_starts_with($subdir, $prefix);
	}

	private function get_mounted() {
		$lines = array();
		$retval = null;
		exec("mount -t fuse.gfarm2fs", $lines, $retval);
		if ($retval !== 0) {
			return null;
		}
		$mounted = array();
		foreach ($lines as $line) {
			if (preg_match('/^.+ on (.+) type fuse(?:\.|\s|$)/', $line, $m) === 1) {
				$mounted[] = $m[1];
			}
		}
		return $mounted;
	}

	public $LOG_PREFIX = "MountpointsCleanup(Gfarm): ";

	public function debug($msg) {
		if ($this->enable_debug) {
			syslog(LOG_DEBUG, Storage\Gfarm::mask_hash($this->LOG_PREFIX . $msg));
		}
	}

	public function info($msg) {
		syslog(LOG_INFO, Storage\Gfarm::mask_hash($this->LOG_PREFIX . $msg));
	}

	public function error($msg) {
		syslog(LOG_ERR, Storage\Gfarm::mask_hash($this->LOG_PREFIX . $msg));
	}

	protected function run($arguments) {
		$this->debug("start");
		$service = \OC::$server->get(\OCA\Files_External\Service\GlobalStoragesService::class);
		// OCA\Files_External\Lib\StorageConfig
		$configs = $service->getStorageForAllUsers();

		$mountpoint_list = array();

		foreach ($configs as $config) {
			// OCA\Files_External\Lib\Backend\Backend
			$back = $config->getBackend()->jsonSerialize();
			if ($back['identifier'] !== Backend\Gfarm::ID) {
				continue;
			}
			//$this->debug("backend=" . print_r($back, true));

			$storage = null;
			try {
				// OCA\Files_External\Lib\Auth\AuthMechanism;
				$auth = $config->getAuthMechanism();
				$auth->manipulateStorageConfig($config);
				$config->setBackendOption('mount', false); // initialize only
				$opts = $config->getBackendOptions();
				$storage = new Storage\Gfarm($opts);
			} catch (Throwable $e) {
				// Exception and Error (TypeError etc.)
				$this->debug($e->__toString());
				// next entry
				continue;
			}

			try {
				$mountpoint = realpath($storage->mountpoint);
				if (! $mountpoint) {
					$mountpoint = $storage->mountpoint;
				}
			} catch (Throwable $e) {
				$mountpoint = $storage->mountpoint;
			}
			$mountpoint_list[] = $mountpoint;
			$this->debug("mountpoint from DB: " . $mountpoint);
		}

		// umount
		$pool = realpath(Storage\Gfarm::GFARM_MOUNTPOINT_POOL);
		$mounted_list = $this->get_mounted();
		foreach (($mounted_list ?? array()) as $mounted) {
			$this->debug("mountpoint from mount command: " . $mounted);
			if ($this->is_subdir($pool, $mounted)
				&& ! in_array($mounted, $mountpoint_list, true)) {
				// umount unknown mp (removed or changed from settings)
				try {
					$rc = Storage\Gfarm::umount_static($this, $mounted);
					if ($rc === 0) {
						$this->info("auto umount: " . $mounted);
					} else {
						$this->error("auto umount failed (status=" . $rc . "): " . $mounted);
					}
				} catch (Throwable $e) {
					// ignore
				}
			}
		}
		// Remove leftover files only when the list of mounted mountpoints
		// is available.  Files of entries that cannot be initialized now
		// (e.g. temporary errors) may be removed; they are created again
		// from the configuration when the storage is mounted.
		if ($mounted_list === null) {
			$this->debug("skip cleanup of leftover files: cannot get mounted list");
		} else {
			$this->cleanup_unconfigured_files($pool, $mountpoint_list, $mounted_list);
		}
		return true;
	}

	private function jwt_agent_stop($mountpoint) {
		try {
			class_exists(Storage\Gfarm::class);  // defines GfarmAuthXOAuth2JWTAgent
			Storage\GfarmAuthXOAuth2JWTAgent::jwt_agent_stop($this, $mountpoint);
		} catch (Throwable $e) {
			$this->debug($e->__toString());
		}
	}

	// Remove leftover credential files (shared key, proxy certificate, JWT)
	// and directories of mountpoints that are no longer configured, also
	// when they are not mounted any more (e.g. unmounted by a container
	// restart before the configuration was deleted).
	// Safety: entries of configured or mounted mountpoints, entries newer
	// than 10 minutes and entries on another filesystem are never touched.
	// No recursion (one level only).
	private function cleanup_unconfigured_files($pool, $mountpoint_list, $mounted_list) {
		if (! $pool) {
			return;
		}
		$pool_stat = @stat($pool);
		if ($pool_stat === false) {
			return;
		}
		$min_age = 600;
		$now = time();
		$entries = @scandir($pool);
		if ($entries === false) {
			return;
		}
		foreach ($entries as $name) {
			if ($name === '.' || $name === '..'
				|| $name === '.jwt-agent-limit.lock'
				|| strncmp($name, 'SUPPORT_AUTH_TYPE_', 18) === 0) {
				continue;
			}
			$path = $pool . '/' . $name;
			if (in_array($path, $mounted_list, true)) {
				continue;
			}
			$configured = false;
			foreach ($mountpoint_list as $mp) {
				if ($path === $mp
					|| strncmp($path, $mp . '.', strlen($mp) + 1) === 0) {
					$configured = true;
					break;
				}
			}
			if ($configured) {
				continue;
			}
			$st = @lstat($path);
			if ($st === false || ($now - $st['mtime']) < $min_age
				|| $st['dev'] !== $pool_stat['dev']) {
				continue;
			}
			if (is_link($path) || is_file($path)) {
				if (@unlink($path)) {
					$this->info("removed leftover file: " . $path);
				}
			} elseif (is_dir($path)) {
				if (substr($path, -4) === '.jwt') {
					// stop jwt-agent before removing its token file
					// (<mountpoint>.jwt/token.jwt)
					$this->jwt_agent_stop(substr($path, 0, -4));
				}
				$subentries = @scandir($path);
				if ($subentries === false) {
					continue;
				}
				foreach ($subentries as $sub) {
					if ($sub === '.' || $sub === '..') {
						continue;
					}
					$sp = $path . '/' . $sub;
					$sst = @lstat($sp);
					if ($sst !== false && $sst['dev'] === $pool_stat['dev']
						&& ! is_dir($sp)) {
						@unlink($sp);
					}
				}
				if (@rmdir($path)) {
					$this->info("removed leftover directory: " . $path);
				}
			}
		}
	}
}
