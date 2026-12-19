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

use Somethingwithproof\Fabric\AbilitiesProvider;
use Somethingwithproof\Fabric\CascProvider;
use Somethingwithproof\Fabric\ConfigCodec;
use Somethingwithproof\Fabric\ConfigRepository;
use Somethingwithproof\Fabric\ConfigService;
use Somethingwithproof\Fabric\CredentialRepository;
use Somethingwithproof\Fabric\DeviceMaintenance;
use Somethingwithproof\Fabric\DoctorProvider;
use Somethingwithproof\Fabric\FabricHealthRepository;
use Somethingwithproof\Fabric\FabricRepository;
use Somethingwithproof\Fabric\FixedClock;
use Somethingwithproof\Fabric\HealthEvaluator;
use Somethingwithproof\Fabric\MaintMaintenance;
use Somethingwithproof\Fabric\NodeRepository;
use Somethingwithproof\Fabric\NodeSweepRepository;
use Somethingwithproof\Fabric\RelinkRepository;
use Somethingwithproof\Fabric\ReplicatorRepository;
use Somethingwithproof\Fabric\SampleRepository;
use Somethingwithproof\Fabric\Schema;
use Somethingwithproof\Fabric\Settings;
use Somethingwithproof\Fabric\SettingsRepository;

beforeEach(function () {
	$GLOBALS['__fabric_db_exec'] = [];
	$GLOBALS['__fabric_db_rows'] = [];
});

it('honors Cacti Maint maintenance windows in health evaluation and port error reporting', function () {
	$now = 1800000000;

	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings'                 => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric'     => [[
			'id' => 1, 'name' => 'ib0', 'backend' => 'diags', 'poller_id' => 1,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
		'FROM plugin_fabric_health'     => [[
			'fabric_id' => 1, 'discovery_attempt' => $now - 30, 'discovery_success' => $now - 30,
			'discovery_error' => '', 'links_success' => $now - 30, 'links_error' => '',
		]],
		'FROM plugin_fabric_node '      => [[
			'id' => 10, 'fabric_id' => 1, 'guid' => '0x0002c90300a00000', 'node_type' => 'switch',
			'port_count' => 36, 'host_id' => 42, 'presence' => 'present', 'identity' => 'ok', 'description' => 'sw01',
		]],
		'FROM plugin_fabric_node_sweep' => [['node_id' => 10, 'outcome' => 'failed']],
		'FROM plugin_fabric_port'       => [[
			'node_id' => 10, 'port_number' => 1, 'presence' => 'present',
			'logical_state' => 'active', 'phys_state' => 'linkup',
			'active_width' => 1, 'active_speed' => 'edr', 'best_width' => 4, 'best_speed' => 'edr', 'has_peer' => 1, 'link_observed_at' => $now,
		]],
		'FROM plugin_fabric_sample'     => [],
		'FROM plugin_fabric_relink'     => [],
	];

	$maint = new class implements DeviceMaintenance {
		public function inMaintenance(int $hostId): bool {
			return $hostId === 42;
		}
	};

	$clock = new FixedClock($now);
	$eval  = new HealthEvaluator(
		new FabricRepository(false, $clock),
		new NodeRepository(false),
		new FabricHealthRepository(false),
		new NodeSweepRepository(false),
		new RelinkRepository(false, $clock),
		new SampleRepository(false),
		$clock,
		$maint,
		Settings::fromRow([]),
		new Schema(false),
	);

	$report = $eval->evaluate();
	expect($report['status'])->toBe('pass')
		->and($report['summary']['nodes_in_maintenance'])->toBe(1)
		->and($report['summary']['degraded_ports'])->toBe(0);

	$errors = $eval->portErrors(null, 50, static fn (int $h): bool => $h === 42, false);
	expect($errors)->toHaveCount(1)
		->and($errors[0]['inMaintenance'])->toBeTrue();
});

function fabric_test_link_health(FixedClock $clock): HealthEvaluator {
	return new HealthEvaluator(
		new FabricRepository(false, $clock),
		new NodeRepository(false),
		new FabricHealthRepository(false),
		new NodeSweepRepository(false),
		new RelinkRepository(false, $clock),
		new SampleRepository(false),
		$clock,
		new MaintMaintenance(),
		Settings::fromRow([]),
		new Schema(false),
	);
}

it('keeps a remote fabric in warning until link reads resume after discovery', function (?int $offset, string $status) {
	$now   = 1800000000;
	$clock = new FixedClock($now);
	$last  = $offset === null ? 0 : $now + $offset;

	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings'             => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric' => [[
			'id' => 1, 'name' => 'ib-remote', 'backend' => 'diags', 'poller_id' => 3,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
		// A lost sweep claim can leave the last successful link read untouched.
		'FROM plugin_fabric_health' => [[
			'fabric_id' => 1, 'discovery_attempt' => $now, 'discovery_success' => $now,
			'links_attempt' => $last, 'links_success' => $last, 'links_error' => '',
		]],
	];
	$eval   = fabric_test_link_health($clock);
	$doctor = new DoctorProvider($eval);
	$report = $eval->evaluate();
	expect($report['status'])->toBe($status)
		->and($report['fabrics'][0]['status'])->toBe($status)
		->and($report['fabrics'][0]['freshness'])->toBe('current')
		->and($doctor->checks()[1]['status'])->toBe($status === 'pass' ? 'ok' : 'warn');

	$GLOBALS['__fabric_db_rows']['FROM plugin_fabric_health'][0]['links_attempt'] = $now;
	$GLOBALS['__fabric_db_rows']['FROM plugin_fabric_health'][0]['links_success'] = $now;
	expect($doctor->checks()[1]['status'])->toBe('ok')
		->and($eval->evaluate()['warnings'])->toBe([]);
})->with([
	'never read'           => [null, 'warn'],
	'three intervals'      => [-900, 'pass'],
	'stale'                => [-901, 'warn'],
	'one interval ahead'   => [300, 'pass'],
	'after clock rollback' => [301, 'warn'],
]);

it('does not count a skipped port as healthy or degraded from an expired link state', function () {
	$now = 1800000000;
	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings'             => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric' => [[
			'id' => 1, 'name' => 'ib-remote', 'backend' => 'diags', 'poller_id' => 3,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
		'FROM plugin_fabric_health' => [[
			'fabric_id' => 1, 'discovery_success' => $now, 'links_success' => $now, 'links_skipped' => 1,
		]],
		'FROM plugin_fabric_node ' => [[
			'id' => 10, 'fabric_id' => 1, 'guid' => '0x0002c90300a00000', 'node_type' => 'switch',
			'port_count' => 36, 'host_id' => 42, 'presence' => 'present', 'identity' => 'ok',
		]],
		'FROM plugin_fabric_port' => [[
			'node_id' => 10, 'port_number' => 1, 'presence' => 'present', 'link_observed_at' => $now - 901,
			'logical_state' => 'active', 'phys_state' => 'linkup',
			'active_width' => 4, 'active_speed' => 'edr', 'best_width' => 4, 'best_speed' => 'edr', 'has_peer' => 1,
		]],
	];
	$eval   = fabric_test_link_health(new FixedClock($now));
	$errors = static fn () => $eval->portErrors(1, 50, static fn (int $id): bool => $id === 42, false);
	expect((new DoctorProvider($eval))->checks()[1]['status'])->toBe('warn');

	$port = &$GLOBALS['__fabric_db_rows']['FROM plugin_fabric_port'][0];
	$port['active_width'] = 1;
	expect($eval->evaluate()['summary']['degraded_ports'])->toBe(0)
		->and($errors())->toBe([]);

	$GLOBALS['__fabric_db_rows']['FROM plugin_fabric_sample'] = [['port_number' => 1, 'counter_group' => 'basic', 'error' => 'timeout']];
	expect($errors()[0])->toMatchArray(['linkCondition' => 'unknown', 'sampleError' => 'timeout']);

	$port['link_observed_at'] = $now;
	expect($eval->evaluate()['summary']['degraded_ports'])->toBe(1)
		->and($errors()[0]['linkCondition'])->toBe('below_best');
	$port['active_width'] = 4;
	$GLOBALS['__fabric_db_rows']['FROM plugin_fabric_sample'] = [];
	expect($eval->evaluate()['status'])->toBe('pass');
});

it('registers read-only MCP abilities gated by View realm and Doctor + CasC providers', function () {
	$clock = new FixedClock(1800000000);
	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings' => [['value' => (string) Schema::VERSION]],
	];

	$maint = new class implements DeviceMaintenance {
		public function inMaintenance(int $hostId): bool {
			return false;
		}
	};

	$eval = new HealthEvaluator(
		new FabricRepository(false, $clock),
		new NodeRepository(false),
		new FabricHealthRepository(false),
		new NodeSweepRepository(false),
		new RelinkRepository(false, $clock),
		new SampleRepository(false),
		$clock,
		$maint,
		Settings::fromRow([]),
		new Schema(false),
	);

	$registrar = new class {
		/** @var array<string, string> */
		public array $categories = [];
		/** @var array<string, array<string, mixed>> */
		public array $abilities = [];

		public function registerCategory(string $id, string $label): void {
			$this->categories[$id] = $label;
		}

		/** @param array<string, mixed> $def */
		public function register(string $id, array $def): void {
			$this->abilities[$id] = $def;
		}
	};

	$provider = new AbilitiesProvider(
		$eval,
		static fn (int $userId): bool => $userId === 5,
		static fn (int $userId, int $hostId): bool => $userId === 5,
		static fn (int $userId): bool => false,
	);
	$provider->register($registrar);

	expect(array_keys($registrar->abilities))->toBe(['fabric-list-fabrics', 'fabric-get-health', 'fabric-list-port-errors'])
		->and($registrar->categories)->toBe(['fabric' => 'InfiniBand Fabric']);

	foreach ($registrar->abilities as $id => $def) {
		expect(array_keys($def))->toBe(['label', 'description', 'category', 'input_schema', 'output_schema', 'annotations', 'permission', 'execute'])
			->and($def['annotations'])->toBe(['readOnly' => true, 'destructive' => false, 'idempotent' => true])
			->and(($def['permission'])(5))->toBeTrue($id)
			->and(($def['permission'])(99))->toBeFalse($id);
	}

	$healthResult = ($registrar->abilities['fabric-get-health']['execute'])(5, new stdClass());
	expect($healthResult['status'])->toBe('pass')
		->and($healthResult['schemaCurrent'])->toBeTrue();

	// Doctor checks (evaluated canonical descriptors, status ok|warn|fail|info)
	$checks = (new DoctorProvider($eval))->checks();
	expect(array_column($checks, 'id'))->toBe(['fabric.schema', 'fabric.poller_freshness', 'fabric.identity_conflicts', 'fabric.ufm_vault']);

	foreach ($checks as $check) {
		expect($check)->toHaveKeys(['id', 'plugin', 'category', 'title', 'status', 'message', 'details', 'remediation'])
			->and($check['plugin'])->toBe('fabric')
			->and(['ok', 'warn', 'fail', 'info'])->toContain($check['status'])
			->and($check['status'])->toBe('ok')
			->and($check['message'])->not->toBe('');
	}

	$hookChecks = fabric_doctor_register_checks(['mode' => 'run', 'plugin' => 'fabric']);
	expect(array_is_list($hookChecks))->toBeTrue()
		->and(array_key_exists('mode', $hookChecks))->toBeFalse()
		->and(array_column($hookChecks, 'id'))->toBe(['fabric.schema', 'fabric.poller_freshness', 'fabric.identity_conflicts', 'fabric.ufm_vault']);

	// CasC provider (1-arg ProviderRegistrar contract on array<string, mixed>)
	$casc = (new CascProvider(new ConfigService(
		new SettingsRepository(false),
		new FabricRepository(false, $clock),
		new CredentialRepository(false, $clock),
		new ConfigRepository(false),
	)))->descriptor();

	expect($casc['slug'])->toBe('fabric')
		->and($casc['schemaVersion'])->toBe('1.0');

	$exported = ($casc['export'])([]);
	expect($exported)->toHaveKeys(['config', 'reference'])
		->and($exported['config']['schema_version'])->toBe(ConfigCodec::VERSION)
		->and(($casc['validate'])($exported['config']))->toBe([])
		->and(($casc['validate'])($exported))->toBe([])
		->and(($casc['validate'])(['schema_version' => 999]))->not->toBeEmpty()
		->and(($casc['plan'])($exported['config'], []))->toBe([]);

	$desired = $exported['config'];
	$desired['settings']['fabric_mad_timeout'] = 2000;
	expect(($casc['plan'])($desired, []))->toHaveCount(1)
		->and(($casc['plan'])(['schema_version' => 999], [])[0]['operation'])->toBe('error')
		->and(($casc['apply'])($desired, 'wrong-hash', [])['ok'])->toBeFalse();

	$cascReg = new class {
		/** @var list<array<string, mixed>> */
		public array $registered = [];

		/** @param array<string, mixed> $descriptor */
		public function register(array $descriptor): void {
			$this->registered[] = $descriptor;
		}
	};
	expect(fabric_casc_register_providers($cascReg))->toBe($cascReg)
		->and($cascReg->registered)->toHaveCount(1)
		->and($cascReg->registered[0]['slug'])->toBe('fabric')
		->and(fabric_casc_register_providers(null)['slug'])->toBe('fabric');

	// Replicator never includes vault key file in non-secret settings.
	$rep = new ReplicatorRepository(false);
	expect($rep->fabricsForPoller(1))->toBe([]);
});

it('registers decoupled doctor_register_debug_info and api_register_resources hooks and ships a valid Config/State schema', function () {
	$now = 1800000000;
	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings'                 => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric'     => [[
			'id' => 1, 'name' => 'ib0', 'backend' => 'diags', 'poller_id' => 1,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
		'FROM plugin_fabric_health'     => [[
			'fabric_id' => 1, 'discovery_attempt' => $now - 30, 'discovery_success' => $now - 30,
			'discovery_error' => '', 'links_success' => $now - 30, 'links_error' => '',
		]],
		'FROM plugin_fabric_node '      => [[
			'id' => 10, 'fabric_id' => 1, 'guid' => '0x0002c90300a00000', 'node_type' => 'switch',
			'port_count' => 36, 'host_id' => 42, 'presence' => 'present', 'identity' => 'ok', 'description' => 'sw01',
		]],
		'FROM plugin_fabric_node_sweep' => [['node_id' => 10, 'outcome' => 'failed']],
		'FROM plugin_fabric_port'       => [[
			'node_id' => 10, 'port_number' => 1, 'presence' => 'present',
			'logical_state' => 'active', 'phys_state' => 'linkup',
			'active_width' => 1, 'active_speed' => 'edr', 'best_width' => 4, 'best_speed' => 'edr', 'has_peer' => 1, 'link_observed_at' => $now,
		]],
		'FROM plugin_fabric_sample'     => [],
		'FROM plugin_fabric_relink'     => [],
	];

	// doctor_register_debug_info returns a plain list and never echoes $context.
	$debugInfo = fabric_doctor_register_debug_info(['plugin' => 'fabric']);
	expect(array_is_list($debugInfo))->toBeTrue()
		->and(array_key_exists('plugin', $debugInfo))->toBeFalse()
		->and($debugInfo)->toHaveCount(1)
		->and($debugInfo[0]['id'])->toBe('fabric.overview')
		->and($debugInfo[0]['plugin'])->toBe('fabric')
		->and($debugInfo[0]['label'])->toBe('InfiniBand Fabric')
		->and($debugInfo[0]['fields'])->toHaveKeys([
			'schema_version',
			'health_status',
			'fabrics_configured',
			'nodes_tracked',
			'degraded_ports',
			'identity_conflicts',
			'ufm_vault_status',
		])
		->and($debugInfo[0]['fields']['ufm_vault_status']['private'])->toBeTrue();

	// Google AIP resource descriptors (canonical lowerCamelCase collections, realm_read, handlers).
	$resources = fabric_api_register_resources([]);
	expect(array_is_list($resources))->toBeTrue()
		->and(array_column($resources, 'collection'))->toBe(['fabricFabrics', 'fabricPorts']);

	foreach ($resources as $descriptor) {
		expect($descriptor['plugin'])->toBe('fabric')
			->and($descriptor['collection'])->toMatch('/^[a-z][A-Za-z0-9]{2,63}$/')
			->and($descriptor['realm_read'])->toBe('fabric.php')
			->and($descriptor['read_only'])->toBeTrue()
			->and(array_keys($descriptor['handlers']))->toBe(['list', 'get'])
			->and(json_encode($descriptor))->not->toContain('ciphertext');
	}

	// Direct ApiResourceProvider handler execution (permitted and denied users).
	$clock = new FixedClock($now);
	$maint = new class implements DeviceMaintenance {
		public function inMaintenance(int $hostId): bool {
			return false;
		}
	};
	$eval = new HealthEvaluator(
		new FabricRepository(false, $clock),
		new NodeRepository(false),
		new FabricHealthRepository(false),
		new NodeSweepRepository(false),
		new RelinkRepository(false, $clock),
		new SampleRepository(false),
		$clock,
		$maint,
		Settings::fromRow([]),
		new Schema(false),
	);
	$apiProvider = new Somethingwithproof\Fabric\ApiResourceProvider(
		$eval,
		static fn (int $u): bool => $u === 5,
		static fn (int $u, int $h): bool => $u === 5 && $h === 42,
		static fn (int $u): bool => false,
	);
	$directResources = $apiProvider->resources();

	expect(($directResources[0]['handlers']['list'])(['user_id' => 5]))->toHaveCount(1)
		->and(($directResources[0]['handlers']['get'])('fabricFabrics/1', ['user_id' => 5])['display_name'])->toBe('ib0')
		->and(($directResources[0]['handlers']['get'])('999', ['user_id' => 5]))->toBeNull()
		->and(($directResources[0]['handlers']['list'])(['user_id' => 99]))->toBe([])
		->and(($directResources[0]['handlers']['get'])('1', ['user_id' => 99]))->toBeNull()
		->and(($directResources[1]['handlers']['list'])(['user_id' => 5, 'query' => ['fabric_id' => 1]]))->toHaveCount(1)
		->and(($directResources[1]['handlers']['get'])('fabricPorts/0x0002c90300a00000:1', ['user_id' => 5])['port_number'])->toBe(1)
		->and(($directResources[1]['handlers']['get'])('missing', ['user_id' => 5]))->toBeNull()
		->and(($directResources[1]['handlers']['list'])(['user_id' => 99]))->toBe([])
		->and(($directResources[1]['handlers']['get'])('0x0002c90300a00000:1', ['user_id' => 99]))->toBeNull();

	$mergedApi = fabric_api_register_resources([['plugin' => 'other', 'collection' => 'otherItems']]);
	expect($mergedApi)->toHaveCount(3)
		->and($mergedApi[1]['collection'])->toBe('fabricFabrics');

	// Static Drupal-style Config vs. State schema parses cleanly and covers all settings and tables.
	$schemaFile = dirname(__DIR__, 2) . '/schema/fabric.schema.yaml';
	expect(is_file($schemaFile))->toBeTrue();

	$tree = Somethingwithproof\Fabric\YamlReader::parse((string) file_get_contents($schemaFile))->data;
	expect($tree['plugin'])->toBe('fabric')
		->and($tree['storage_separation'])->toBe('strict')
		->and($tree['config']['casc_managed'])->toBeTrue()
		->and($tree['state']['casc_managed'])->toBeFalse()
		->and($tree['secret_vault']['casc_managed'])->toBeFalse()
		->and(array_keys($tree['config']['settings']))->toEqualCanonicalizing(Settings::NAMES);

	$configTables = $tree['config']['tables'];
	$vaultTables  = $tree['secret_vault']['tables'];
	$stateTables  = $tree['state']['tables'];
	$allSchema    = array_merge($configTables, $vaultTables, $stateTables);

	expect(array_intersect($configTables, $stateTables))->toBe([])
		->and(array_intersect($configTables, $vaultTables))->toBe([])
		->and(array_intersect($vaultTables, $stateTables))->toBe([])
		->and($allSchema)->toEqualCanonicalizing(array_keys(Schema::tables()));
});

it('fails HealthEvaluator and DoctorProvider when repository reads fail, while keeping empty tables passing', function () {
	$clock = new FixedClock(1800000000);
	$maint = new class implements DeviceMaintenance {
		public function inMaintenance(int $hostId): bool {
			return false;
		}
	};
	$eval = new HealthEvaluator(
		new FabricRepository(false, $clock),
		new NodeRepository(false),
		new FabricHealthRepository(false),
		new NodeSweepRepository(false),
		new RelinkRepository(false, $clock),
		new SampleRepository(false),
		$clock,
		$maint,
		Settings::fromRow([]),
		new Schema(false),
	);

	// Genuine empty inventory passes.
	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings' => [['value' => (string) Schema::VERSION]],
	];
	expect($eval->evaluate()['status'])->toBe('pass');

	// Failed fabric inventory read reports fail, never pass.
	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings'             => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric' => false,
	];
	$report = $eval->evaluate();
	expect($report['status'])->toBe('fail')
		->and($report['warnings'])->toContain('Fabric inventory could not be read from the database.');

	$checks = (new DoctorProvider($eval))->checks();
	$fresh  = array_values(array_filter($checks, static fn (array $c): bool => $c['id'] === 'fabric.poller_freshness'))[0];
	expect($fresh['status'])->toBe('fail');

	// Failed health record or port read on an existing fabric reports fail.
	$GLOBALS['__fabric_db_rows'] = [
		'FROM settings'                 => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric'     => [[
			'id' => 1, 'name' => 'ib0', 'backend' => 'diags', 'poller_id' => 1,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
		'FROM plugin_fabric_health'     => false,
		'FROM plugin_fabric_node '      => [],
		'FROM plugin_fabric_node_sweep' => [],
		'FROM plugin_fabric_relink'     => [],
	];
	$healthFail = $eval->evaluate();
	expect($healthFail['status'])->toBe('fail')
		->and($healthFail['fabrics'][0]['status'])->toBe('fail');
});

it('restricts Admin callbacks in abilities and API hooks to the Fabric Admin realm and passes exec_background a string', function () {
	// RealmRepository::adminRealmIds() returns only realms containing fabric_admin.php.
	$GLOBALS['__fabric_db_rows'] = [
		'FROM plugin_realms' => [
			['id' => 1, 'file' => 'fabric_operator.php'],
			['id' => 2, 'file' => 'fabric.php'],
			['id' => 3, 'file' => 'fabric_admin.php,fabric_health.php'],
		],
	];
	$realms = new Somethingwithproof\Fabric\RealmRepository(false);
	expect($realms->viewRealmIds())->toBe([101, 102, 103])
		->and($realms->adminRealmIds())->toBe([103]);

	if (!function_exists('is_realm_allowed')) {
		function is_realm_allowed(int $realm, int $user = 0): bool {
			return in_array($realm, $GLOBALS['__fabric_user_realms'][$user] ?? [], true);
		}
	}

	if (!function_exists('is_device_allowed')) {
		function is_device_allowed(int $hostId, int $user = 0): bool {
			return in_array($hostId, $GLOBALS['__fabric_user_hosts'][$user] ?? [], true);
		}
	}

	// User 5 has View realm only (102); user 9 has Admin realm (103).
	$GLOBALS['__fabric_user_realms'] = [5 => [102], 9 => [103]];
	$GLOBALS['__fabric_user_hosts']  = [5 => [42], 9 => []];

	expect(fabric_user_view_allowed(5))->toBeTrue()
		->and(fabric_user_admin_allowed(5))->toBeFalse()
		->and(fabric_user_admin_allowed(9))->toBeTrue();

	// Unmapped degraded node must be hidden from View-only user 5 and visible to Admin user 9
	// across BOTH fabric_abilities_register and fabric_api_register_resources.
	$now                         = time();
	$GLOBALS['__fabric_db_rows'] = [
		'FROM plugin_realms'        => [
			['id' => 2, 'file' => 'fabric.php'],
			['id' => 3, 'file' => 'fabric_admin.php,fabric_health.php'],
		],
		'FROM settings'             => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric' => [[
			'id' => 1, 'name' => 'ib0', 'backend' => 'diags', 'poller_id' => 1,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
		'FROM plugin_fabric_node'   => [[
			'id' => 10, 'fabric_id' => 1, 'guid' => '0x0002c90300a00000', 'node_type' => 'switch',
			'port_count' => 36, 'host_id' => 0, 'presence' => 'present', 'identity' => 'ok', 'description' => 'unmapped-sw',
		]],
		'FROM plugin_fabric_port'   => [[
			'node_id' => 10, 'port_number' => 1, 'presence' => 'present',
			'logical_state' => 'active', 'phys_state' => 'linkup',
			'active_width' => 1, 'active_speed' => 'edr', 'best_width' => 4, 'best_speed' => 'edr', 'has_peer' => 1, 'link_observed_at' => $now,
		]],
		'FROM plugin_fabric_sample' => [],
	];

	$registrar = new class {
		/** @var array<string, array<string, mixed>> */
		public array $abilities = [];

		public function registerCategory(string $id, string $label): void {
		}

		/** @param array<string, mixed> $def */
		public function register(string $id, array $def): void {
			$this->abilities[$id] = $def;
		}
	};
	fabric_abilities_register($registrar);

	$viewPorts  = ($registrar->abilities['fabric-list-port-errors']['execute'])(5, new stdClass())['ports'];
	$adminPorts = ($registrar->abilities['fabric-list-port-errors']['execute'])(9, new stdClass())['ports'];
	expect($viewPorts)->toBe([])
		->and($adminPorts)->toHaveCount(1)
		->and($adminPorts[0]['nodeDescription'])->toBe('unmapped-sw');

	$resources = fabric_api_register_resources([]);
	$apiView   = ($resources[1]['handlers']['list'])(['user_id' => 5]);
	$apiAdmin  = ($resources[1]['handlers']['list'])(['user_id' => 9]);
	expect($apiView)->toBe([])
		->and($apiAdmin)->toHaveCount(1);

	// fabric_poller_bottom() passes a string argument list (never an array) to exec_background().
	if (!function_exists('exec_background')) {
		function exec_background(string $filename, string $args = '', string $redirect_args = ''): void {
			$GLOBALS['__fabric_exec_bg'][] = ['bin' => $filename, 'args' => $args];
		}
	}

	$GLOBALS['__fabric_exec_bg']             = [];
	$GLOBALS['__fabric_options']['path_php_binary'] = PHP_BINARY;
	$GLOBALS['__fabric_db_rows']             = [
		'FROM settings'             => [['value' => (string) Schema::VERSION]],
		'FROM plugin_fabric_fabric' => [[
			'id' => 7, 'name' => 'ib-due', 'backend' => 'diags', 'poller_id' => 1,
			'sweep_interval' => 300, 'adapter' => 'mlx5_0', 'adapter_port' => 1, 'admin_state' => 'enabled',
		]],
		'FROM plugin_fabric_health' => [],
	];

	fabric_poller_bottom();

	expect($GLOBALS['__fabric_exec_bg'])->toHaveCount(1)
		->and($GLOBALS['__fabric_exec_bg'][0]['args'])->toBeString()
		->and($GLOBALS['__fabric_exec_bg'][0]['args'])->toContain('poller_fabric.php')
		->and($GLOBALS['__fabric_exec_bg'][0]['args'])->toContain('--fabric=7');
});
