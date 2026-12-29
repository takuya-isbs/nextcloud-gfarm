<?php
// Minimum stubs of the Nextcloud classes used by files_external_gfarm.
// Only what the app calls is implemented.  The behavior of the real
// classes is tested by test/regression.sh.
declare(strict_types=1);

namespace {
	class OC {
		public static $server;
	}
	class OC_User {
		public static function getUser() { return 'alice'; }
	}
	class TestLog {
		public static array $messages = [];
	}
}

namespace OCP {
	interface IConfig {}
	interface IL10N {}
	interface IUser { public function getUID(); }
}

namespace OCP\Files {
	class StorageNotAvailableException extends \Exception {}
	class StorageAuthException extends StorageNotAvailableException {}
}

namespace OC\Files\Storage {
	class Local {
		public function __construct($arguments) {}
		public function opendir($path) { return 'parent'; }
		public function getMetaData($path): ?array { return ['parent']; }
		public function fopen($path, $mode) { return 'parent'; }
		public function mkdir($path): bool { return true; }
		public function touch($path, $mtime = null): bool { return true; }
		public function file_exists($path): bool { return true; }
		public function is_dir($path): bool { return true; }
		public function stat($path): array|false { return ['parent']; }
		public function rmdir($path): bool { return true; }
		public function is_file($path): bool { return true; }
		public function filetype($path): string|false { return 'file'; }
		public function filesize($path): int|float|false { return 0; }
		public function filemtime($path): int|false { return 0; }
		public function file_get_contents($path): string|false { return 'parent'; }
		public function file_put_contents($path, $data): int|float|false { return 0; }
		public function unlink($path): bool { return true; }
		public function rename($path1, $path2): bool { return true; }
		public function copy($path1, $path2): bool { return true; }
		public function writeStream($path, $stream, $size = null): int { return 0; }
	}
}

namespace OCP\AppFramework\Utility {
	interface ITimeFactory {}
}

namespace OCP\BackgroundJob {
	interface IJob { public const TIME_INSENSITIVE = 0; }
	class TimedJob implements IJob {
		public function __construct($time) {}
		public function setInterval($s) {}
		public function setTimeSensitivity($s) {}
	}
}

namespace OCA\Files_External\Service {
	class BackendService {
		public const VISIBILITY_NONE = 0;
		public const VISIBILITY_DEFAULT = 3;
	}
	class GlobalStoragesService {
		public array $configs = [];
		public function getStorageForAllUsers() { return $this->configs; }
	}
}

namespace OCA\Files_External\Lib {
	class DefinitionParameter {
		public const VALUE_BOOLEAN = 1;
		public const VALUE_PASSWORD = 2;
		public const FLAG_OPTIONAL = 1;
		public function __construct($name, $text) {}
		public function __call($name, $args) { return $this; }
	}
	class StorageConfig {
		public const MOUNT_TYPE_ADMIN = 1;
		public const MOUNT_TYPE_PERSONAL = 2;
		public $backend, $auth;
		public function __construct(public array $options = [],
			public $type = null, public array $users = []) {}
		public function getBackendOption($k) { return $this->options[$k] ?? null; }
		public function setBackendOption($k, $v) { $this->options[$k] = $v; }
		public function getBackendOptions() { return $this->options; }
		public function getType() { return $this->type; }
		public function getApplicableUsers() { return $this->users; }
		public function getBackend() { return $this->backend; }
		public function getAuthMechanism() { return $this->auth; }
	}
	trait Setters {
		public $visibility = \OCA\Files_External\Service\BackendService::VISIBILITY_DEFAULT;
		public $identifier, $scheme;
		public function setIdentifier($v) { $this->identifier = $v; return $this; }
		public function setScheme($v) { $this->scheme = $v; return $this; }
		public function getScheme() { return $this->scheme; }
		public function setVisibility($v) { $this->visibility = $v; return $this; }
		public function validateStorage(StorageConfig $s): bool { return true; }
		public function jsonSerialize(): array { return ['identifier' => $this->identifier]; }
		public function __call($name, $args) { return $this; }
	}
}

namespace OCA\Files_External\Lib\Auth {
	class AuthMechanism { use \OCA\Files_External\Lib\Setters; }
}

namespace OCA\Files_External\Lib\Auth\Password {
	class Password {}
}

namespace OCA\Files_External\Lib\Backend {
	class Backend {
		use \OCA\Files_External\Lib\Setters;
		public array $auth_schemes = [];
		public function addAuthScheme($v) { $this->auth_schemes[] = $v; return $this; }
	}
}

// Functions called without a namespace in the app
namespace OCA\Files_external_gfarm\Storage {
	function syslog($priority, $message) { \TestLog::$messages[] = $message; }
	function sleep($seconds) { return 0; }
}

namespace OCA\Files_external_gfarm\Cron {
	function syslog($priority, $message) { \TestLog::$messages[] = $message; }
}
