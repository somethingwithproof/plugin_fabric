<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_fabric, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_fabric
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

use Somethingwithproof\Fabric\Schema;

beforeEach(function () {
	$GLOBALS['__fabric_db_exec'] = [];
	$GLOBALS['__fabric_db_rows'] = [];
	$GLOBALS['__fabric_db_fail'] = [];
	$GLOBALS['__fabric_log']     = [];
});

it('migrates cleanly from main schema version 2 to version 3 and is idempotent', function () {
	if (!function_exists('api_plugin_db_table_create')) {
		function api_plugin_db_table_create(string $plugin, string $table, array $data): void {
			$GLOBALS['__fabric_created_tables'][] = [$plugin, $table];
		}
	}

	$GLOBALS['__fabric_created_tables'] = [];
	$GLOBALS['__fabric_db_rows']        = [
		'SELECT value FROM settings WHERE name = ?' => [['value' => '2']],
		'information_schema.COLUMNS'                => [['c' => 0]],
		'information_schema.TABLES'                 => [['c' => 1]],
	];

	$schema = new Schema(false);
	expect($schema->migrate())->toBeTrue();

	$sqls = array_column($GLOBALS['__fabric_db_exec'], 'sql');

	expect(array_filter($sqls, static fn (string $s): bool => str_contains($s, 'ADD COLUMN `ufm_url`')))->not->toBeEmpty()
		->and(array_filter($sqls, static fn (string $s): bool => str_contains($s, 'ADD COLUMN `ufm_ca_file`')))->not->toBeEmpty()
		->and(array_filter($sqls, static fn (string $s): bool => str_contains($s, 'ADD COLUMN `ufm_spki_pin`')))->not->toBeEmpty()
		->and(array_filter($sqls, static fn (string $s): bool => str_contains($s, 'ADD COLUMN `ufm_credential_id`')))->not->toBeEmpty()
		->and(array_filter($sqls, static fn (string $s): bool => str_contains($s, 'MODIFY COLUMN `adapter`')))->not->toBeEmpty()
		->and(array_filter($sqls, static fn (string $s): bool => str_contains($s, "SET `adapter` = NULL WHERE `backend` = 'ufm'")))->not->toBeEmpty()
		->and($GLOBALS['__fabric_created_tables'])->toBe([['fabric', 'plugin_fabric_secret']])
		->and(array_filter($sqls, static fn (string $s): bool => str_contains($s, 'REPLACE INTO settings')))->not->toBeEmpty();

	// Idempotent second run at version 3 issues zero schema-mutating writes.
	$GLOBALS['__fabric_db_exec']        = [];
	$GLOBALS['__fabric_created_tables'] = [];
	$GLOBALS['__fabric_db_rows']        = [
		'SELECT value FROM settings WHERE name = ?' => [['value' => (string) Schema::VERSION]],
	];

	expect($schema->isCurrent())->toBeTrue()
		->and($schema->migrate())->toBeTrue()
		->and($GLOBALS['__fabric_db_exec'])->toBe([])
		->and($GLOBALS['__fabric_created_tables'])->toBe([]);
});

it('retries a migration when its version could not be saved', function () {
	$schema = new Schema(false);
	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings'              => [['value' => '1']],
		'information_schema.COLUMNS' => [['COUNT(*)' => 1]],
	];
	$GLOBALS['__fabric_db_fail'] = ['REPLACE INTO settings'];
	$GLOBALS['__fabric_log']     = [];

	try {
		expect($schema->migrate(2))->toBeFalse()
			->and(array_column($GLOBALS['__fabric_log'], 'message'))->toContain('ERROR: Could not record schema version 2')
			->and(array_column($GLOBALS['__fabric_log'], 'message'))->not->toContain('NOTE: Schema migrated to version 2');

		$GLOBALS['__fabric_db_fail'] = [];
		$GLOBALS['__fabric_db_exec'] = [];
		expect($schema->migrate(2))->toBeTrue()
			->and(array_column($GLOBALS['__fabric_db_exec'], 'params'))->toContain(['fabric_schema_version', '2'])
			->and(array_column($GLOBALS['__fabric_log'], 'message'))->toContain('NOTE: Schema migrated to version 2');
	} finally {
		$GLOBALS['__fabric_db_fail'] = [];
		$GLOBALS['__fabric_db_rows'] = [];
		$GLOBALS['__fabric_db_exec'] = [];
		$GLOBALS['__fabric_log']     = [];
	}
});

it('refuses schema downgrade when stored version exceeds code version', function () {
	$GLOBALS['__fabric_db_rows'] = [
		'SELECT value FROM settings WHERE name = ?' => [['value' => (string) (Schema::VERSION + 5)]],
	];

	$schema = new Schema(false);
	expect($schema->migrate())->toBeFalse()
		->and($GLOBALS['__fabric_db_exec'])->toBe([]);
});
