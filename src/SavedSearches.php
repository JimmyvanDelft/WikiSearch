<?php

namespace WikiSearch;

use InvalidArgumentException;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

final class SavedSearches {
	public const TABLE = 'search_saved_query';

	public static function db(): IDatabase {
		return MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
	}

	public static function enabled(): bool {
		return MediaWikiServices::getInstance()->getMainConfig()->get( 'WikiSearchEnableSavedSearches' );
	}

	public static function alertsEnabled(): bool {
		return self::enabled() && \ExtensionRegistry::getInstance()->isLoaded( 'Echo' );
	}

	public static function store( int $user, int $page, array $query, bool $saved ): void {
		$db = self::db();
		$hash = hash( 'sha256', json_encode( [ $page, $query['term'], $query['filter'] ], JSON_THROW_ON_ERROR ) );
		$now = wfTimestampNow();
		$update = [ 'ssq_updated' => $now ];
		if ( $saved ) {
			$update['ssq_saved'] = 1;
		}

		$db->newInsertQueryBuilder()->insertInto( self::TABLE )->row( [
			'ssq_user' => $user,
			'ssq_hash' => $hash,
			'ssq_page' => $page,
			'ssq_query' => json_encode( $query, JSON_THROW_ON_ERROR ),
			'ssq_updated' => $now,
			'ssq_saved' => (int)$saved,
		] )->onDuplicateKeyUpdate()->uniqueIndexFields( [ 'ssq_user', 'ssq_hash' ] )
			->set( $update )->caller( __METHOD__ )->execute();

		// Keep the most recent 100 unsaved searches per account.
		$ids = $db->newSelectQueryBuilder()->select( 'ssq_id' )->from( self::TABLE )
			->where( [ 'ssq_user' => $user, 'ssq_saved' => 0, 'ssq_checkpoint' => null ] )
			->orderBy( [ 'ssq_updated', 'ssq_id' ], 'DESC' )->offset( 100 )->limit( 100 )
			->caller( __METHOD__ )->fetchFieldValues();
		if ( $ids ) {
			$db->newDeleteQueryBuilder()->deleteFrom( self::TABLE )
				->where( [ 'ssq_user' => $user, 'ssq_id' => $ids, 'ssq_saved' => 0, 'ssq_checkpoint' => null ] )
				->caller( __METHOD__ )->execute();
		}
	}

	public static function parseFilters( string $json ): array {
		$filters = json_decode( $json, true );
		if ( !is_array( $filters ) || substr( ltrim( $json ), 0, 1 ) !== '[' ) {
			throw new InvalidArgumentException( 'Invalid filters' );
		}
		foreach ( $filters as $filter ) {
			if ( !is_array( $filter ) || !isset( $filter['key'] ) || !is_string( $filter['key'] ) ) {
				throw new InvalidArgumentException( 'Invalid filter' );
			}
		}
		return $filters;
	}

	public static function linkParameters( array $query ): array {
		$filters = $query['urlfilters'] ?? '';
		if ( $filters === '' ) {
			$parts = [];
			foreach ( self::parseFilters( $query['filter'] ) as $filter ) {
				$key = $filter['key'];
				if ( isset( $filter['range'] ) ) {
					$parts[] = 'range_customrange_' . $key . '^^' . ( $filter['range']['gte'] ?? '' )
						. '_' . ( $filter['range']['lte'] ?? '' );
					continue;
				}
				if ( ( $filter['type'] ?? null ) === 'query' ) {
					$key = 'query_' . $key;
				}
				foreach ( (array)( $filter['value'] ?? [] ) as $value ) {
					if ( is_scalar( $value ) ) {
						$parts[] = $key . '^^' . $value;
					}
				}
			}
			$filters = implode( '~~', $parts );
		}
		return array_filter( [ 'term' => $query['displayterm'] ?? $query['term'], 'filters' => $filters ],
			static function ( $value ) {
				return $value !== '';
			} );
	}
}
