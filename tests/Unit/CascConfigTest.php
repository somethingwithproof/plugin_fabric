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

use Somethingwithproof\Fabric\ConfigCodec;
use Somethingwithproof\Fabric\ConfigException;
use Somethingwithproof\Fabric\ConfigRepository;
use Somethingwithproof\Fabric\ConfigService;
use Somethingwithproof\Fabric\CredentialRepository;
use Somethingwithproof\Fabric\FabricRepository;
use Somethingwithproof\Fabric\FixedClock;
use Somethingwithproof\Fabric\SettingsRepository;

beforeEach(function () {
	$GLOBALS['__fabric_db_exec'] = [];
	$GLOBALS['__fabric_db_rows'] = [];
	$GLOBALS['__fabric_db_fail'] = [];
});

it('exports YAML and XML with vault keyfile and UFM credential secrets redacted', function () {
	$GLOBALS['__fabric_db_rows'] = [
		'FROM poller'               => [
			['id' => 1, 'name' => 'Main Poller'],
			['id' => 2, 'name' => 'Remote Poller'],
		],
		'FROM settings'             => [
			['name' => 'fabric_tool_dir', 'value' => '/usr/sbin'],
			['name' => 'fabric_vault_key_file', 'value' => '/etc/cacti/fabric-vault.key'],
		],
		'FROM plugin_fabric_secret' => [
			['id' => 3, 'name' => 'ufm-ro', 'auth_type' => 'token', 'username' => '', 'key_id' => 'abcdef0123456789', 'updated_at' => 1000],
		],
		'FROM plugin_fabric_fabric' => [
			[
				'id'                => 1,
				'name'              => 'ib-ufm',
				'backend'           => 'ufm',
				'poller_id'         => 2,
				'sweep_interval'    => 300,
				'adapter'           => '',
				'adapter_port'      => 0,
				'admin_state'       => 'enabled',
				'ufm_url'           => 'https://ufm.example.org',
				'ufm_ca_file'       => '/etc/ssl/ufm-ca.pem',
				'ufm_spki_pin'      => '',
				'ufm_credential_id' => 3,
			],
		],
	];

	$clock   = new FixedClock(1800000000);
	$service = new ConfigService(
		new SettingsRepository(false),
		new FabricRepository(false, $clock),
		new CredentialRepository(false, $clock),
		new ConfigRepository(false),
	);

	$yaml = $service->export(ConfigCodec::YAML);
	$xml  = $service->export(ConfigCodec::XML);

	expect($yaml)->toContain('schema_version: 1')
		->and($yaml)->toContain('[REDACTED]')
		->and($yaml)->toContain('ufm_credential_ref: ufm-ro')
		->and($yaml)->not->toContain('/etc/cacti/fabric-vault.key')
		->and($xml)->toContain('<fabric-config schema_version="1">')
		->and($xml)->toContain('[REDACTED]')
		->and($xml)->not->toContain('/etc/cacti/fabric-vault.key');

	// Both exported formats round-trip cleanly with zero validation errors.
	expect($service->validate(ConfigCodec::parse(ConfigCodec::YAML, $yaml)))->toBe([])
		->and($service->validate(ConfigCodec::parse(ConfigCodec::XML, $xml)))->toBe([]);
});

it('rejects XXE DOCTYPE declarations in XML and inline secrets in YAML', function () {
	expect(fn () => ConfigCodec::parse(ConfigCodec::XML, '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><fabric-config schema_version="1"/>'))
		->toThrow(ConfigException::class);

	$clock   = new FixedClock(1800000000);
	$service = new ConfigService(
		new SettingsRepository(false),
		new FabricRepository(false, $clock),
		new CredentialRepository(false, $clock),
		new ConfigRepository(false),
	);

	$yaml = "schema_version: 1\nfabrics:\n  - name: bad\n    backend: ufm\n    ufm_url: 'https://ufm.example.org'\n    ufm_token: leaked\n";
	$errs = $service->validate(ConfigCodec::parse(ConfigCodec::YAML, $yaml));

	expect($errs)->not->toBeEmpty()
		->and($errs[0])->toContain('inline secrets are forbidden');
});

it('plans deterministic diffs and enforces confirmation hash on apply', function () {
	$GLOBALS['__fabric_db_rows'] = [
		'FROM poller' => [
			['id' => 1, 'name' => 'Main Poller'],
			['id' => 2, 'name' => 'Remote Poller'],
		],
	];
	$clock   = new FixedClock(1800000000);
	$service = new ConfigService(
		new SettingsRepository(false),
		new FabricRepository(false, $clock),
		new CredentialRepository(false, $clock),
		new ConfigRepository(false),
	);

	$yaml = "schema_version: 1\nsettings:\n  fabric_command_timeout: 90\nfabrics:\n  - name: compute-ib\n    backend: diags\n    poller_id: 2\n    sweep_interval: 300\n    adapter: mlx5_0\n    adapter_port: 1\n    admin_state: enabled\n";
	$tree = ConfigCodec::parse(ConfigCodec::YAML, $yaml);
	$plan = $service->plan($tree);

	expect($plan->hasErrors())->toBeFalse()
		->and($plan->isEmpty())->toBeFalse()
		->and(strlen($plan->id()))->toBe(16)
		->and($plan->settingsChanges)->toBe(['fabric_command_timeout' => '90'])
		->and($plan->fabricChanges)->toHaveCount(1);

	// Wrong confirmation hash refuses without writing.
	expect($service->apply($tree, 'wronghash'))->not->toBeEmpty()
		->and($GLOBALS['__fabric_db_exec'])->toBe([]);

	// Exact confirmation hash applies settings and fabric.
	expect($service->apply($tree, $plan->id()))->toBe([])
		->and($GLOBALS['__fabric_db_exec'])->not->toBeEmpty();
});

it('fails export and planning when database reads fail, while allowing empty installations', function () {
	$clock   = new FixedClock(1800000000);
	$service = new ConfigService(
		new SettingsRepository(false),
		new FabricRepository(false, $clock),
		new CredentialRepository(false, $clock),
		new ConfigRepository(false),
	);

	// Genuinely empty installation exports and plans cleanly.
	$GLOBALS['__fabric_db_rows'] = [];
	$emptyYaml                   = $service->export(ConfigCodec::YAML);
	expect($emptyYaml)->toContain('schema_version: 1')
		->and($service->plan(ConfigCodec::parse(ConfigCodec::YAML, $emptyYaml))->hasErrors())->toBeFalse();

	// Failed inventory read fails export explicitly.
	$GLOBALS['__fabric_db_rows'] = ['FROM plugin_fabric_fabric' => false];
	expect(fn () => $service->export(ConfigCodec::YAML))->toThrow(ConfigException::class);

	// Failed settings read fails export and refuses planning/apply.
	$GLOBALS['__fabric_db_rows'] = ['FROM settings' => false];
	expect(fn () => $service->export(ConfigCodec::YAML))->toThrow(ConfigException::class);

	$tree = ConfigCodec::parse(ConfigCodec::YAML, "schema_version: 1\nsettings:\n  fabric_command_timeout: 60\n");
	$plan = $service->plan($tree);
	expect($plan->hasErrors())->toBeTrue()
		->and($plan->errors[0])->toContain('Unable to read current Fabric settings')
		->and($service->apply($tree, 'anyhash'))->not->toBeEmpty();

	// Failed credentials read fails export explicitly.
	$GLOBALS['__fabric_db_rows'] = ['FROM plugin_fabric_secret' => false];
	expect(fn () => $service->export(ConfigCodec::YAML))->toThrow(ConfigException::class);

	// Failed poller read refuses planning.
	$GLOBALS['__fabric_db_rows'] = ['FROM poller' => false];
	expect($service->plan($tree)->hasErrors())->toBeTrue();
});

it('rejects mistyped fabric fields, unregistered pollers, and duplicate diagnostics adapter ports', function () {
	$clock   = new FixedClock(1800000000);
	$service = new ConfigService(
		new SettingsRepository(false),
		new FabricRepository(false, $clock),
		new CredentialRepository(false, $clock),
		new ConfigRepository(false),
	);

	$GLOBALS['__fabric_db_rows'] = [
		'FROM poller' => [['id' => 1, 'name' => 'Main Poller']],
		'FROM plugin_fabric_fabric' => [[
			'id' => 1, 'name' => 'existing-ib', 'backend' => 'diags', 'poller_id' => 1,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
	];

	// Mistyped admin_state (boolean false) must be rejected, never defaulted to enabled.
	$boolState = "schema_version: 1\nfabrics:\n  - name: bad-state\n    backend: diags\n    adapter: mlx5_1\n    adapter_port: 1\n    admin_state: false\n";
	expect($service->validate(ConfigCodec::parse(ConfigCodec::YAML, $boolState)))->not->toBeEmpty();

	// Mistyped poller_id (string '2') must be rejected, never defaulted to 1.
	$strPoller = "schema_version: 1\nfabrics:\n  - name: bad-poller-type\n    backend: diags\n    poller_id: '2'\n    adapter: mlx5_1\n    adapter_port: 1\n";
	expect($service->validate(ConfigCodec::parse(ConfigCodec::YAML, $strPoller)))->not->toBeEmpty();

	// Unregistered poller_id 999 must be rejected.
	$badPoller = "schema_version: 1\nfabrics:\n  - name: missing-poller\n    backend: diags\n    poller_id: 999\n    adapter: mlx5_1\n    adapter_port: 1\n";
	$errs      = $service->validate(ConfigCodec::parse(ConfigCodec::YAML, $badPoller));
	expect($errs)->not->toBeEmpty()
		->and($errs[0])->toContain('not a registered Cacti poller');

	// Duplicate diagnostics port against unchanged existing row is rejected.
	$dupExisting = "schema_version: 1\nfabrics:\n  - name: clash-existing\n    backend: diags\n    poller_id: 1\n    adapter: mlx5_0\n    adapter_port: 1\n";
	$dupErrs     = $service->validate(ConfigCodec::parse(ConfigCodec::YAML, $dupExisting));
	expect($dupErrs)->not->toBeEmpty()
		->and($dupErrs[0])->toContain('Duplicate diagnostics adapter port');

	// Duplicate diagnostics port between two new fabrics in the document is rejected.
	$dupDoc = "schema_version: 1\nfabrics:\n  - name: new-a\n    backend: diags\n    poller_id: 1\n    adapter: mlx5_2\n    adapter_port: 1\n  - name: new-b\n    backend: diags\n    poller_id: 1\n    adapter: mlx5_2\n    adapter_port: 1\n";
	expect($service->validate(ConfigCodec::parse(ConfigCodec::YAML, $dupDoc)))->not->toBeEmpty();

	// Multiple UFM fabrics on the same poller with disabled admin_state are valid.
	$multiUfm = "schema_version: 1\nfabrics:\n  - name: ufm-a\n    backend: ufm\n    poller_id: 1\n    admin_state: disabled\n    ufm_url: 'https://ufm-a.example.org'\n  - name: ufm-b\n    backend: ufm\n    poller_id: 1\n    ufm_url: 'https://ufm-b.example.org'\n";
	expect($service->validate(ConfigCodec::parse(ConfigCodec::YAML, $multiUfm)))->toBe([]);
});
