<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;
use Wikimedia\Rdbms\IDBAccessObject;
use WikiSearch\SavedSearches;
use WikiSearch\SearchAlert;
use WikiSearch\SearchEngineConfig;
use WikiSearch\SearchEngineFactory;

require_once __DIR__ . '/../../../maintenance/Maintenance.php';

final class SendWikiSearchAlerts extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Send Echo notifications for matching new or revised pages.' );
		$this->requireExtension( 'WikiSearch' );
		$this->requireExtension( 'Echo' );
	}

	public function execute() {
		if ( !SavedSearches::alertsEnabled() ) {
			$this->fatalError( 'WikiSearch saved searches and Echo must be enabled.' );
		}
		$db = SavedSearches::db();
		$lock = 'wikisearch-search-alerts';
		if ( !$db->lock( $lock, __METHOD__, 0 ) ) {
			$this->output( "Another search alerts process holds the lock.\n" );
			return;
		}
		try {
			$this->runAlerts();
		} finally {
			$db->unlock( $lock, __METHOD__ );
		}
	}

	private function runAlerts(): void {
		$db = SavedSearches::db();
		$delay = MediaWikiServices::getInstance()->getMainConfig()->get( 'WikiSearchAlertIndexDelay' );
		$upper = (int)$db->newSelectQueryBuilder()->select( 'MAX(rev_id)' )->from( 'revision' )
			->where( $db->expr( 'rev_timestamp', '<=', $db->timestamp( time() - $delay ) ) )
			->caller( __METHOD__ )->fetchField();
		$after = 0;
		$failed = 0;
		do {
			$rows = $db->newSelectQueryBuilder()->select( '*' )->from( SavedSearches::TABLE )->where( [
				$db->expr( 'ssq_id', '>', $after ), $db->expr( 'ssq_checkpoint', '<', $upper ),
			] )->orderBy( 'ssq_id' )->limit( 100 )->caller( __METHOD__ )->fetchResultSet();
			foreach ( $rows as $row ) {
				$after = (int)$row->ssq_id;
				try {
					$this->processAlert( $row, $upper );
				} catch ( Throwable $e ) {
					// Keep the checkpoint on transient failures and continue with other subscribers.
					$failed++;
					$this->error( 'Search alert ' . $after . ' failed (' . get_class( $e ) . ').' );
				}
			}
		} while ( $rows->numRows() === 100 );
		if ( $failed ) {
			$this->fatalError( "$failed search alerts will be retried." );
		}
	}

	private function processAlert( stdClass $row, int $upper ): void {
		$services = MediaWikiServices::getInstance();
		$user = $services->getUserFactory()->newFromId( (int)$row->ssq_user );
		$searchPage = $services->getTitleFactory()->newFromID( (int)$row->ssq_page );
		if ( !$user->isRegistered() || !$searchPage || !SearchAlert::canRead( $user, $searchPage ) ) {
			return;
		}
		$config = SearchEngineConfig::newFromDatabase( $searchPage );
		if ( !$config ) {
			return;
		}
		$query = json_decode( $row->ssq_query, true, 512, JSON_THROW_ON_ERROR );
		$context = RequestContext::getMain();
		$previousRequest = $context->getRequest();
		$previousUser = $context->getUser();
		$context->setUser( $user );
		$context->setRequest( new FauxRequest( [
			'meta' => 'WikiSearch', 'pageid' => (int)$row->ssq_page, 'term' => $query['term'],
		] ) );
		try {
			$hasMatch = $this->hasMatch( $user, $config, $query, (int)$row->ssq_checkpoint, $upper );
		} finally {
			$context->setUser( $previousUser );
			$context->setRequest( $previousRequest );
		}

		$db = SavedSearches::db();
		$db->doAtomicSection( __METHOD__, static function () use ( $db, $row, $upper, $hasMatch ): void {
			$db->newUpdateQueryBuilder()->update( SavedSearches::TABLE )->set( [ 'ssq_checkpoint' => $upper ] )
				->where( [ 'ssq_id' => (int)$row->ssq_id, 'ssq_checkpoint' => (int)$row->ssq_checkpoint ] )
				->caller( __METHOD__ )->execute();
			if ( $hasMatch && $db->affectedRows() ) {
				$event = EchoEvent::create( [
					'type' => SearchAlert::TYPE,
					'extra' => [ 'subscriber' => (int)$row->ssq_user, 'search-id' => (int)$row->ssq_id ],
				] );
				if ( !$event ) {
					throw new RuntimeException( 'Echo could not create the notification' );
				}
			}
		} );
	}

	private function hasMatch( User $user, SearchEngineConfig $config, array $query, int $lower, int $upper ): bool {
		$engine = ( new SearchEngineFactory( $config ) )->fromAPIParameters(
			$query['term'], 0, 100, $query['filter'], null, null
		);
		$search = $engine->getQueryEngine()->toQuery();
		$body = &$search['body'];
		unset( $body['aggs'], $body['aggregations'], $body['highlight'], $body['from'] );
		$body['_source'] = [ 'subject' ];
		$body['sort'] = [ [ 'subject.rev_id' => 'asc' ] ];
		$filters = [
			[ 'range' => [ 'subject.rev_id' => [ 'gt' => $lower, 'lte' => $upper ] ] ],
			[ 'term' => [ 'subject.subobject.keyword' => '' ] ],
			[ 'term' => [ 'subject.interwiki.keyword' => '' ] ],
		];
		if ( isset( $body['post_filter'] ) ) {
			$filters[] = $body['post_filter'];
		}
		$body['post_filter'] = [ 'bool' => [ 'filter' => $filters ] ];
		$revisions = MediaWikiServices::getInstance()->getRevisionLookup();
		do {
			$response = $engine->doQuery( $search );
			if ( !empty( $response['timed_out'] ) || !empty( $response['_shards']['failed'] ) ) {
				throw new RuntimeException( 'Incomplete search response' );
			}
			$hits = $response['hits']['hits'];
			foreach ( $hits as $hit ) {
				$subject = $hit['_source']['subject'];
				if ( !empty( $subject['subobject'] ) || !empty( $subject['interwiki'] ) ) {
					continue;
				}
				$title = Title::makeTitleSafe( (int)$subject['namespace'], $subject['title'] );
				$current = $title ? $revisions->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST ) : null;
				if ( $current && $current->getId() === (int)$subject['rev_id'] && SearchAlert::canRead( $user, $title )
				) {
					return true;
				}
			}
			if ( $hits ) {
				$body['search_after'] = end( $hits )['sort'];
			}
		} while ( count( $hits ) === 100 );
		return false;
	}
}

$maintClass = SendWikiSearchAlerts::class;
require RUN_MAINTENANCE_IF_MAIN;
