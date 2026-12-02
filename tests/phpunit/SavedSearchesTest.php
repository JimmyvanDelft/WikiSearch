<?php

namespace WikiSearch\Tests;

use InvalidArgumentException;
use MediaWikiUnitTestCase;
use WikiSearch\SavedSearches;

/**
 * @covers \WikiSearch\SavedSearches
 */
final class SavedSearchesTest extends MediaWikiUnitTestCase {
	public function testReopenFilterFromApi(): void {
		$this->assertSame(
			[ 'term' => 'ventilation', 'filters' => 'Topic^^Prevention~~Topic^^Surveillance' ],
			SavedSearches::linkParameters( [
				'term' => 'ventilation',
				'filter' => '[{"key":"Topic","value":["Prevention","Surveillance"]}]',
			] )
		);
	}

	public function testReopenPreservesFrontendUrlParameters(): void {
		$this->assertSame(
			[ 'term' => 'ventilation', 'filters' => 'range_customrange_Published^^2026-01-01_2026-01-31' ],
			SavedSearches::linkParameters( [
				'term' => 'ventilation~',
				'displayterm' => 'ventilation',
				'filter' => '[]',
				'urlfilters' => 'range_customrange_Published^^2026-01-01_2026-01-31',
			] )
		);
	}

	public function testRejectsObjectInsteadOfFilterList(): void {
		$this->expectException( InvalidArgumentException::class );
		SavedSearches::parseFilters( '{}' );
	}
}
