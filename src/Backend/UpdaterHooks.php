<?php

namespace MediaWiki\Extension\OAuth\Backend;

use MediaWiki\Installer\DatabaseUpdater;
use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;

/**
 * Class containing updater functions for an OAuth environment
 */
class UpdaterHooks implements LoadExtensionSchemaUpdatesHook {
	/**
	 * @param DatabaseUpdater $updater
	 * @return bool
	 */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dbType = $updater->getDB()->getType();

		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-oauth',
			'addTable',
			'oauth_registered_consumer',
			$this->getPath( 'tables-generated.sql', $dbType ),
			true
		] );

		// 1.48
		$updater->addExtensionUpdateOnVirtualDomain( [
			'virtual-oauth',
			'addField',
			'oauth_registered_consumer',
			'oarc_metadata',
			$this->getPath( 'patch-oauth_registered_consumer-oarc_metadata.sql', $dbType ),
			true
		] );

		return true;
	}

	/**
	 * @param string $filename Name of the patch file (without path).
	 *    The file should be in the schema/<dbtype>/ directory.
	 * @param string $dbType 'mysql', 'postgres' or 'sqlite'
	 * @return string
	 */
	private function getPath( $filename, $dbType ) {
		$base = dirname( dirname( __DIR__ ) ) . '/schema';
		return "$base/$dbType/$filename";
	}
}
