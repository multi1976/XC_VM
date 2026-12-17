<?php

use PHPUnit\Framework\TestCase;
use XcVm\Public\Controllers\Admin\TableController;

/**
 * The bouquet editor's "Add / Remove whole category" asks for every item of a
 * category of one kind: the type filter must match the picker of that kind.
 */
final class BouquetCategoryQueryTest extends TestCase {
	public function testEachKindListsItsOwnItems(): void {
		$this->assertStringContainsString('(`type` = 1 OR `type` = 3)', (string) TableController::bouquetCategoryQuery('stream'));
		$this->assertStringContainsString('`type` = 2', (string) TableController::bouquetCategoryQuery('movies'));
		$this->assertStringContainsString('`type` = 4', (string) TableController::bouquetCategoryQuery('radios'));
		$this->assertStringContainsString('FROM `streams_series`', (string) TableController::bouquetCategoryQuery('series'));
		foreach (['stream', 'movies', 'radios', 'series'] as $rKind) {
			$this->assertStringContainsString("JSON_CONTAINS(`category_id`, ?, '\$')", (string) TableController::bouquetCategoryQuery($rKind));
		}
	}

	public function testAnUnknownKindAsksNothing(): void {
		$this->assertNull(TableController::bouquetCategoryQuery('lines'));
		$this->assertNull(TableController::bouquetCategoryQuery(''));
	}
}
