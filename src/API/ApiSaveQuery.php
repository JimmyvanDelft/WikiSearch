<?php

namespace WikiSearch\API;

use InvalidArgumentException;
use MediaWiki\Api\ApiBase;
use MediaWiki\MediaWikiServices;
use WikiSearch\SavedSearches;
use WikiSearch\SearchEngineConfig;
use WikiSearch\SearchEngineException;
use WikiSearch\SearchEngineFactory;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\StringDef;

final class ApiSaveQuery extends ApiBase {
	public function execute() {
		$user = $this->getUser();
		if ( !SavedSearches::enabled() || !$user->isRegistered() ) {
			$this->dieWithError( 'wikisearch-saved-queries-unavailable' );
		}
		$this->checkUserRightsAny( $this->getConfig()->get( 'WikiSearchAPIRequiredRights' ) );
		$params = $this->extractRequestParams();
		$title = MediaWikiServices::getInstance()->getTitleFactory()->newFromID( $params['pageid'] );
		if ( !$title || !$this->getAuthority()->authorizeRead( 'read', $title ) ) {
			$this->dieWithError( 'wikisearch-api-invalid-pageid' );
		}
		$config = SearchEngineConfig::newFromDatabase( $title );
		if ( !$config ) {
			$this->dieWithError( 'wikisearch-api-invalid-pageid' );
		}
		try {
			$filters = SavedSearches::parseFilters( $params['filter'] );
			$term = trim( $params['term'] );
			if ( $term === '' && !$filters ) {
				throw new InvalidArgumentException( 'Empty search' );
			}
			$filter = json_encode( $filters, JSON_THROW_ON_ERROR );
			( new SearchEngineFactory( $config ) )->fromAPIParameters( $term, 0, 1, $filter, null, null );
		} catch ( InvalidArgumentException | SearchEngineException | \TypeError $e ) {
			$this->dieWithError( 'wikisearch-saved-queries-invalid' );
		}
		SavedSearches::store( $user->getId(), $params['pageid'], [
			'term' => $term,
			'filter' => $filter,
			'displayterm' => $params['displayterm'] ?? $term,
			'urlfilters' => $params['urlfilters'],
		], $params['saved'] );
		$this->getResult()->addValue( null, $this->getModuleName(), [ 'result' => 'success' ] );
	}

	public function getAllowedParams(): array {
		return [
			'pageid' => [ ParamValidator::PARAM_TYPE => 'integer', ParamValidator::PARAM_REQUIRED => true ],
			'term' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_DEFAULT => '',
				StringDef::PARAM_MAX_BYTES => 1024 ],
			'filter' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_DEFAULT => '[]',
				StringDef::PARAM_MAX_BYTES => 8192 ],
			'displayterm' => [ ParamValidator::PARAM_TYPE => 'string', StringDef::PARAM_MAX_BYTES => 1024 ],
			'urlfilters' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_DEFAULT => '',
				StringDef::PARAM_MAX_BYTES => 8192 ],
			'saved' => [ ParamValidator::PARAM_TYPE => 'boolean', ParamValidator::PARAM_DEFAULT => true ],
		];
	}

	public function needsToken(): string {
		return 'csrf';
	}

	public function isWriteMode(): bool {
		return true;
	}

	public function mustBePosted(): bool {
		return true;
	}
}
