<?php

namespace WikiSearch;

use EchoEvent;
use ExtensionRegistry;
use EchoEventPresentationModel;
use MediaWiki\MediaWikiServices;
use SpecialPage;

final class SearchAlert extends EchoEventPresentationModel {
	public const TYPE = 'wikisearch-new-results';

	public static function register( array &$events, array &$categories ): void {
		if ( !SavedSearches::enabled() ) {
			return;
		}
		$categories[self::TYPE] = [ 'priority' => 3 ];
		$events[self::TYPE] = [
			'category' => self::TYPE,
			'group' => 'neutral',
			'section' => 'message',
			'presentation-model' => self::class,
			'user-locators' => [ self::class . '::locateSubscriber' ],
		];
	}

	public static function locateSubscriber( EchoEvent $event ): array {
		$id = (int)$event->getExtraParam( 'subscriber' );
		$user = MediaWikiServices::getInstance()->getUserFactory()->newFromId( $id );
		return $user->isRegistered() ? [ $id => $user ] : [];
	}

	public function getIconType() {
		return 'chat';
	}

	public function getHeaderMessage() {
		return $this->msg( 'wikisearch-alert-notification' );
	}

	public function getPrimaryLink() {
		return [
			'url' => SpecialPage::getTitleFor( 'WikiSearchSavedSearches' )->getLocalURL()
				. '#saved-search-' . (int)$this->event->getExtraParam( 'search-id' ),
			'label' => $this->msg( 'wikisearchsavedsearches' )->text(),
		];
	}

	public static function canRead( \User $user, \Title $title ): bool {
		$services = MediaWikiServices::getInstance();
		if ( !$user->isAllowedAny( ...$services->getMainConfig()->get( 'WikiSearchAPIRequiredRights' ) )
			|| !$services->getPermissionManager()->userCan( 'read', $user, $title )
		) {
			return false;
		}
		$check = $services->getMainConfig()->get( 'WikiSearchAlertCanRead' );
		if ( is_callable( $check ) ) {
			return $check( $user, $title );
		}
		// WikiGuard 0.4 disables its policy resolver in maintenance processes.
		return !ExtensionRegistry::getInstance()->isLoaded( 'WikiGuard' );
	}
}
