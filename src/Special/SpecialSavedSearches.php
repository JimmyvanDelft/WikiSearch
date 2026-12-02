<?php

namespace WikiSearch\Special;

use Html;
use MediaWiki\MediaWikiServices;
use SpecialPage;
use WikiSearch\SavedSearches;

final class SpecialSavedSearches extends SpecialPage {
	public function __construct() {
		parent::__construct( 'WikiSearchSavedSearches' );
	}

	public function isListed() {
		return SavedSearches::enabled();
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->getOutput()->enableClientCache( false );
		$this->requireLogin( 'wikisearch-saved-queries-unavailable' );
		$this->checkPermissions();
		if ( !SavedSearches::enabled() ) {
			$this->getOutput()->addWikiMsg( 'wikisearch-saved-queries-unavailable' );
			return;
		}

		$user = $this->getUser();
		$request = $this->getRequest();
		$db = SavedSearches::db();
		if ( $request->wasPosted() ) {
			if ( !$user->matchEditToken( $request->getText( 'token' ) ) ) {
				$this->getOutput()->addWikiMsg( 'sessionfailure' );
				return;
			}
			$where = [ 'ssq_id' => $request->getInt( 'id' ), 'ssq_user' => $user->getId() ];
			$operation = $request->getVal( 'operation' );
			if ( $operation === 'delete' ) {
				$db->newDeleteQueryBuilder()->deleteFrom( SavedSearches::TABLE )->where( $where )
					->caller( __METHOD__ )->execute();
			} elseif ( $operation === 'disable' || ( $operation === 'enable' && SavedSearches::alertsEnabled() ) ) {
				$checkpoint = $operation === 'enable'
					? (int)$db->newSelectQueryBuilder()->select( 'MAX(rev_id)' )->from( 'revision' )
						->caller( __METHOD__ )->fetchField()
					: null;
				$update = [ 'ssq_checkpoint' => $checkpoint ];
				if ( $operation === 'enable' ) {
					$update['ssq_saved'] = 1;
				}
				$db->newUpdateQueryBuilder()->update( SavedSearches::TABLE )->set( $update )->where( $where )
					->caller( __METHOD__ )->execute();
			}
			$this->getOutput()->redirect( $this->getPageTitle()->getFullURL() );
			return;
		}

		$rows = $db->newSelectQueryBuilder()->select( '*' )->from( SavedSearches::TABLE )
			->where( [ 'ssq_user' => $user->getId() ] )->orderBy( [ 'ssq_updated', 'ssq_id' ], 'DESC' )
			->caller( __METHOD__ )->fetchResultSet();
		if ( !$rows->numRows() ) {
			$this->getOutput()->addWikiMsg( 'wikisearch-saved-queries-empty' );
			return;
		}
		$services = MediaWikiServices::getInstance();
		$list = '';
		foreach ( $rows as $row ) {
			$searchPage = $services->getTitleFactory()->newFromID( (int)$row->ssq_page );
			$query = json_decode( $row->ssq_query, true );
			$parts = [];
			foreach ( SavedSearches::parseFilters( $query['filter'] ) as $filter ) {
				$parts[] = $filter['key'] . ': ' . implode( ', ', array_filter(
					(array)( $filter['range'] ?? $filter['value'] ?? [] ), 'is_scalar'
				) );
			}
			$label = implode( ' · ', array_filter( [ $query['displayterm'], implode( '; ', $parts ) ] ) );
			if ( $searchPage && $this->getAuthority()->authorizeRead( 'read', $searchPage ) ) {
				$link = Html::element( 'a', [ 'href' => $searchPage->getLocalURL( SavedSearches::linkParameters( $query ) ) ],
					$searchPage->getPrefixedText() . ' — ' . $label );
			} else {
				$link = $this->msg( 'wikisearch-saved-queries-page-unavailable' )->escaped();
			}
			$actions = Html::hidden( 'id', (string)$row->ssq_id ) . Html::hidden( 'token', $user->getEditToken() );
			if ( SavedSearches::alertsEnabled() ) {
				$actions .= $this->operation( $row->ssq_checkpoint === null ? 'enable' : 'disable' ) . ' ';
			}
			$actions .= $this->operation( 'delete' );
			$list .= Html::rawElement( 'li', [
				'class' => 'mb-3', 'id' => 'saved-search-' . (int)$row->ssq_id,
			], $link . ' · ' . Html::element( 'span', [], $this->getLanguage()->userTimeAndDate(
				$row->ssq_updated, $user
			) ) . Html::rawElement( 'form', [
				'method' => 'post', 'action' => $this->getPageTitle()->getLocalURL(),
			], $actions ) );
		}
		$this->getOutput()->addHTML( Html::rawElement( 'ul', [], $list ) );
	}

	private function operation( string $operation ): string {
		return Html::element( 'button', [ 'type' => 'submit', 'name' => 'operation', 'value' => $operation ],
			$this->msg( 'wikisearch-saved-queries-' . $operation )->text() );
	}
}
