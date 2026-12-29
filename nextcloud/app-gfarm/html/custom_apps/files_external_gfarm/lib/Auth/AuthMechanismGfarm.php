<?php
declare(strict_types=1);

namespace OCA\Files_external_gfarm\Auth;

use OCA\Files_External\Lib\Auth\AuthMechanism;
use OCA\Files_External\Lib\DefinitionParameter;
use OCA\Files_External\Lib\StorageConfig;
use OCP\IUser;

class AuthMechanismGfarm extends AuthMechanism {
	// NOTE: cannot be changed after release
	public const SCHEME_GFARM_SHARED_KEY = 'gfarm_shared_key';
	public const SCHEME_GFARM_GSI_MYPROXY = 'gfarm_gsi_myproxy';
	# TODO change name: gfarm_gsi_x509proxy -> gfarm_gsi_x509privkey
	public const SCHEME_GFARM_GSI_X509_PROXY = 'gfarm_gsi_x509proxy';
	//public const SCHEME_GFARM_GSI_X509_PRIVKEY = 'gfarm_gsi_x509privkey';
	public const SCHEME_GFARM_XOAUTH2_JWTAGENT = 'gfarm_xoauth2_jwtagent';

	public const SCHEME_KEY_PREFIX = 'scheme_';

	public const ADMIN_NAME = "__ADMIN__";

	private static function has_scheme($args, $scheme) {
		return isset($args[self::SCHEME_KEY_PREFIX . $scheme]);
	}

	public static function get_scheme($args) {
		if (self::has_scheme($args, self::SCHEME_GFARM_SHARED_KEY)) {
			return self::SCHEME_GFARM_SHARED_KEY;
		} elseif (self::has_scheme($args, self::SCHEME_GFARM_GSI_MYPROXY)) {
			return self::SCHEME_GFARM_GSI_MYPROXY;
		} elseif (self::has_scheme($args, self::SCHEME_GFARM_GSI_X509_PROXY)) {
			return self::SCHEME_GFARM_GSI_X509_PROXY;
		} elseif (self::has_scheme($args, self::SCHEME_GFARM_XOAUTH2_JWTAGENT)) {
			return self::SCHEME_GFARM_XOAUTH2_JWTAGENT;
		}
		return null;
	}

	// The user name is written to files (e.g. the local_user_map of the
	// shared key method), passed to commands, and concatenated with
	// gfarm_dir in Storage\Gfarm::id_init() (SEC-2), so whitespace
	// (including newlines), "/" and control characters are not allowed.
	public static function is_valid_user($user): bool {
		return is_string($user) && $user !== ''
			&& preg_match('/[\s\/\x00-\x1f\x7f]/', $user) !== 1;
	}

	// Validation when the storage is saved (StoragesController::validate()).
	// The same check is done when the storage is used (Storage\Gfarm).
	public function validateStorage(StorageConfig $storage): bool {
		if (! parent::validateStorage($storage)) {
			return false;
		}
		return self::is_valid_user($storage->getBackendOption('user'));
	}

	protected function finish() {
		// Do nothing
	}

	// StorageModifierTrait
	// public function wrapStorage(Storage $storage) {
	// }

	// StorageModifierTrait
	public function manipulateStorageConfig(StorageConfig &$storage, ?IUser $iuser = null) {
		$scheme = $this->getScheme();
		$storage->setBackendOption(self::SCHEME_KEY_PREFIX . $scheme, true);

		$storage->setBackendOption('manipulated', true);

		// @see https://github.com/nextcloud/server/commit/1a5b545fe82ff4d21aac57762ae4a2a3082a0b11
		$personalType = 2;  // From html/apps/files_external/lib/Lib/StorageConfig.php
		if (defined(StorageConfig::class . '::MOUNT_TYPE_PERSONAL')) {  // For NC 29+
			$personalType = StorageConfig::MOUNT_TYPE_PERSONAL;
		} elseif (defined(StorageConfig::class . '::MOUNT_TYPE_PERSONAl')) {
			$personalType = StorageConfig::MOUNT_TYPE_PERSONAl;
		}
		$adminType = 1;  // StorageConfig::MOUNT_TYPE_ADMIN

		$type = $storage->getType();
		if ($type === null) {
			// The type is not set yet when called from the controllers
			// (create, update, status check).  UserStoragesController
			// passes the session user ($iuser), GlobalStoragesController
			// does not.  Do not leave null: mount_type is returned to the
			// client and sent back on update, and null is rejected by
			// DBConfigService::setConfig() (TypeError on NC34).
			$type = ($iuser !== null) ? $personalType : $adminType;
		}
		// StorageConfig::MOUNT_TYPE_*
		$storage->setBackendOption('mount_type', $type);

		$owner = self::ADMIN_NAME;
		if ($type === $personalType) {
			$values = $storage->getApplicableUsers();
			if (count($values) > 0) {
				$owner = $values[0];
			} elseif ($iuser !== null) {
				// not applied yet when called from UserStoragesController
				$owner = $iuser->getUID();
			} else {
				throw new \UnexpectedValueException(
					'no owner of StorageConfig::MOUNT_TYPE_PERSONAL');
			}
			if ($owner === self::ADMIN_NAME) {
				throw new \UnexpectedValueException(
					'invalid owner of StorageConfig::MOUNT_TYPE_PERSONAL');
			}
		}
		$storage->setBackendOption('storage_owner', $owner);

	}
}
