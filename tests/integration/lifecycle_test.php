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

if (PHP_SAPI !== 'cli') {
	exit(1);
}

// The version INFO declares, which Cacti records as the installed version.
define('FABRIC_VERSION', (string) (parse_ini_file(dirname(__DIR__, 2) . '/INFO', true)['info']['version'] ?? ''));

const FABRIC_TABLES = ['plugin_fabric_claim', 'plugin_fabric_fabric', 'plugin_fabric_health', 'plugin_fabric_node', 'plugin_fabric_node_sweep', 'plugin_fabric_port', 'plugin_fabric_relink', 'plugin_fabric_sample', 'plugin_fabric_secret'];

// What the seed action leaves: one fabric and one node.
const FABRIC_SEEDED = ['plugin_fabric_claim' => 0, 'plugin_fabric_fabric' => 1, 'plugin_fabric_health' => 0, 'plugin_fabric_node' => 1, 'plugin_fabric_node_sweep' => 0, 'plugin_fabric_port' => 0, 'plugin_fabric_relink' => 0, 'plugin_fabric_sample' => 0, 'plugin_fabric_secret' => 0];

const FABRIC_HOOKS = ['abilities_register', 'api_register_resources', 'auth_alternate_realms', 'casc_register_providers', 'config_arrays', 'config_settings', 'device_remove', 'doctor_register_checks', 'doctor_register_debug_info', 'draw_navigation_text', 'poller_bottom', 'replicate_out'];

beforeEach(function () {
	lifecycle('reset');
});

afterAll(function () {
	lifecycle('reset');
});

it('installs fresh with tracked tables, hooks, and three realms, leaving the plugin disabled', function () {
	$state = lifecycle('install');

	expect($state['plugin']['status'])->toEqual('4')
		->and($state['plugin']['version'])->toEqual(FABRIC_VERSION)
		->and($state['schema'])->toEqual('3')
		->and(array_keys($state['tables']))->toBe(FABRIC_TABLES)
		->and($state['tracked'])->toBe(FABRIC_TABLES)
		->and(array_keys($state['hooks']))->toBe(FABRIC_HOOKS)
		->and($state['realms'])->toEqual([
			'fabric.php' => 'Fabric View',
			'fabric_admin.php,fabric_health.php' => 'Fabric Admin',
			'fabric_operator.php' => 'Fabric Operator',
		])
		->and($state['admin'])->toBe(2);
});

it('enables and disables through core, keeping records on disable', function () {
	lifecycle('install');
	lifecycle('seed');

	$enabled = lifecycle('enable');
	expect($enabled['plugin']['status'])->toEqual('1')
		->and(array_values(array_unique(array_map('strval', $enabled['hooks']))))->toBe(['1']);

	$disabled = lifecycle('disable');
	expect($disabled['plugin']['status'])->toEqual('4')
		->and($disabled['tables'])->toBe(FABRIC_SEEDED);
});

it('upgrades from an older recorded version and is idempotent on repeated runs', function () {
	lifecycle('install');
	lifecycle('seed');
	lifecycle('set_version', '0.0');

	$first = lifecycle('upgrade');
	expect($first['result'])->toBeTrue()
		->and($first['plugin']['version'])->toEqual(FABRIC_VERSION);

	foreach ([lifecycle('upgrade'), lifecycle('upgrade')] as $run) {
		expect($run['result'])->toBeTrue()
			->and($run['tables'])->toBe($first['tables'])
			->and($run['hooks'])->toBe($first['hooks'])
			->and($run['realms'])->toBe($first['realms'])
			->and($run['tracked'])->toBe(FABRIC_TABLES)
			->and($run['plugin'])->toBe($first['plugin']);
	}

	expect($first['tables'])->toBe(FABRIC_SEEDED);
});

it('re-registers hooks and realms that went missing', function () {
	lifecycle('install');

	$missing = lifecycle('drop_registrations');
	expect($missing['hooks'])->toBe([]);

	$state = lifecycle('upgrade');

	expect($state['result'])->toBeTrue()
		->and(array_keys($state['hooks']))->toBe(FABRIC_HOOKS)
		->and($state['realms'])->toHaveCount(3);
});

it('makes a hook repaired while the plugin is enabled active, and one repaired while disabled not', function () {
	lifecycle('install');
	lifecycle('enable');
	lifecycle('drop_hook', 'draw_navigation_text');

	$enabled = lifecycle('upgrade');
	expect($enabled['hooks'])->toEqual(array_fill_keys(FABRIC_HOOKS, '1'));

	lifecycle('disable');
	lifecycle('drop_hook', 'draw_navigation_text');

	$disabled = lifecycle('upgrade');
	expect($disabled['hooks']['draw_navigation_text'])->toEqual('0');
});

it('finishes an upgrade that was interrupted after creating only some tables', function () {
	lifecycle('install');
	lifecycle('seed');
	lifecycle('drop_table', 'plugin_fabric_sample');
	lifecycle('set_schema', '0');
	lifecycle('set_version', '0.0');

	$state = lifecycle('upgrade');

	expect($state['result'])->toBeTrue()
		->and(array_keys($state['tables']))->toBe(FABRIC_TABLES)
		->and($state['tables']['plugin_fabric_node'])->toBe(1)
		->and($state['schema'])->toEqual('3')
		->and($state['plugin']['version'])->toEqual(FABRIC_VERSION);
});

it('does not advance past a migration that did not run', function () {
	lifecycle('install');
	lifecycle('set_schema', '0');

	$stopped = lifecycle('migrate_through', '0');
	expect($stopped['result'])->toBeTrue()
		->and($stopped['schema'])->toEqual('0');

	$finished = lifecycle('upgrade');
	expect($finished['schema'])->toEqual('3');
});

it('refuses a schema newer than the code and leaves the recorded version alone', function () {
	lifecycle('install');
	lifecycle('set_schema', '99');
	lifecycle('set_version', '0.0');

	$state = lifecycle('upgrade');

	expect($state['result'])->toBeFalse()
		->and($state['plugin']['version'])->toEqual('0.0')
		->and($state['schema'])->toEqual('99');
});

it('keeps tables on uninstall by default, and drops them only when the box was cleared', function () {
	lifecycle('install');
	lifecycle('seed');

	$kept = lifecycle('uninstall');
	expect(array_keys($kept['tables']))->toBe(FABRIC_TABLES)
		->and($kept['tables']['plugin_fabric_fabric'])->toBe(1)
		->and($kept['tracked'])->toBe([])
		->and($kept['hooks'])->toBe([])
		->and($kept['realms'])->toBe([]);

	// A reinstall reuses the kept tables and their rows.
	$reinstalled = lifecycle('install');
	expect($reinstalled['plugin']['status'])->toEqual('4')
		->and($reinstalled['tables']['plugin_fabric_fabric'])->toBe(1)
		->and($reinstalled['tracked'])->toBe(FABRIC_TABLES);

	lifecycle('set_setting', 'fabric_uninstall_keep_tables=');

	$dropped = lifecycle('uninstall');
	expect($dropped['plugin'])->toBeEmpty()
		->and($dropped['tables'])->toBe([])
		->and($dropped['schema'])->toBeEmpty();
});

it('honours keep tables on uninstall when the runtime is refused', function () {
	lifecycle('install');
	lifecycle('seed');

	$kept = lifecycle('uninstall_unbooted');
	expect($kept['tables']['plugin_fabric_fabric'])->toBe(1)
		->and($kept['tracked'])->toBe([]);

	lifecycle('reset');
	lifecycle('install');
	lifecycle('set_setting', 'fabric_uninstall_keep_tables=');

	$dropped = lifecycle('uninstall_unbooted');
	expect($dropped['tables'])->toBe([])
		->and($dropped['schema'])->toBeEmpty();
});

it('grants realms on install but never on a repair a viewer triggers', function () {
	expect(lifecycle('install')['admin'])->toBe(2);

	$repair = lifecycle('repair_as_viewer');
	expect($repair['realms'])->toHaveCount(3)
		->and($repair['result'])->toBe(['viewer_realms' => 0]);
});

it('refuses to sweep a fabric assigned to another poller, with a logged reason', function () {
	lifecycle('install');
	lifecycle('enable');

	$r = lifecycle('remote_poller')['result'];

	expect($r['status'])->toBe(1)
		->and($r['stderr'])->toContain('Fabric is assigned to another poller')
		->and($r['stdout'])->toBe('')
		->and($r['logged'])->toBeTrue()
		->and($r['health'])->toBe(0);
});

it('follows a reboot, a link flap, and a replaced switch without losing a record', function () {
	lifecycle('install');

	$r     = lifecycle('change_flow')['result'];
	$steps = $r['steps'];
	$start = $steps['import'];

	// Two switches of 36 ports and four adapters.
	expect($start['nodes'])->toHaveCount(6)
		->and($start['ports'])->toHaveCount(76);

	foreach ($steps as $name => $step) {
		expect($step['errors'])->toBe(['', ''], $name);
	}

	// What a step changed: node or port => its new state. A record that was
	// deleted and written again shows as a new id or first sight.
	$changed = function (array $step, string $kind) use ($start): array {
		$states = [];

		expect(array_diff_key($start[$kind], $step[$kind]))->toBe([]);

		foreach ($start[$kind] as $key => $row) {
			$field = $kind === 'nodes' ? 'id' : 'since';
			expect($step[$kind][$key][$field])->toBe($row[$field], $key);

			if ($step[$kind][$key]['state'] !== $row['state']) {
				$states[$key] = $step[$kind][$key]['state'];
			}
		}

		return $states;
	};

	// The host is away: its own records go missing, the port facing it down.
	expect($changed($steps['rebooting'], 'nodes'))->toBe([$r['host'] => 'missing/ok'])
		->and($changed($steps['rebooting'], 'ports'))->toBe([$r['facing'] => 'present/down', $r['host'] . ':1' => 'missing/active']);

	expect($changed($steps['link_down'], 'nodes'))->toBe([])
		->and($changed($steps['link_down'], 'ports'))->toBe([$r['leaf0'] . ':30' => 'present/down', $r['leaf1'] . ':30' => 'present/down']);

	// Both recover to the same records, and nothing is proposed.
	expect($steps['rebooted'])->toBe($start)
		->and($steps['link_up'])->toBe($start);

	// REQ-INV-006: the new switch is proposed once for its four cables, and
	// both records stay until an operator decides.
	$last = $steps['switch_replaced'];
	expect($changed($last, 'nodes'))->toBe([$r['leaf1'] => 'missing/ok'])
		->and(array_keys(array_diff_key($last['nodes'], $start['nodes'])))->toBe([$r['new']])
		->and($last['nodes'][$r['new']]['state'])->toBe('present/ok')
		->and(array_keys($changed($last, 'ports')))->each->toStartWith($r['leaf1'] . ':')
		->and($changed($last, 'ports'))->toHaveCount(36)
		->and(array_diff_key($last['ports'], $start['ports']))->toHaveCount(36)
		->and($last['proposals'])->toBe([['old' => $r['leaf1'], 'new' => $r['new']]]);

	// The next swap shows only a missing switch first. Its replacement is
	// proposed once it is there, for that switch and not the one before it.
	$late = $steps['switch_replaced_late'];
	expect($steps['switch_off']['nodes'][$r['new']]['state'])->toBe('missing/ok')
		->and($steps['switch_off']['proposals'])->toBe($last['proposals'])
		->and($late['nodes'][$r['next']]['state'])->toBe('present/ok')
		->and($late['proposals'])->toBe([['old' => $r['leaf1'], 'new' => $r['new']], ['old' => $r['new'], 'new' => $r['next']]])
		->and($steps['switch_much_later']['nodes'][$r['last']]['state'])->toBe('present/ok')
		->and($steps['switch_much_later']['proposals'])->toBe($late['proposals']);
});

it('sweeps a fake fabric into the real schema and keeps the last good inventory on broken output', function () {
	lifecycle('install');

	$r      = lifecycle('sweep_flow')['result'];
	$import = $r['steps']['import'];

	// 4 adapters, one switch: 5 nodes. Ports: the switch's 36, which
	// iblinkinfo reports under its port 0 GUID, and each adapter's linked
	// port. An adapter port without a link has no port GUID in the
	// discovery, so its link record stays unmatched.
	expect($import['error'])->toBe('')
		->and($import['nodes'])->toHaveCount(5)
		->and(array_unique(array_values($import['nodes'])))->toBe(['present/ok'])
		->and($import['ports'])->toBe(36 + 4)
		->and($import['below_best'])->toBe(2)
		->and($import['swept'])->toBe(5)
		->and($import['samples'])->toBeGreaterThan(0)
		->and($r['tools'])->toBe(['ibnetdiscover', 'iblinkinfo', 'perfquery'])
		->and($r['resets'])->toBe(0);

	// REQ-INV-002: an identity attribute changed, so a conflict, never a silent update.
	expect($r['steps']['conflict']['nodes'][$r['conflicted']])->toBe('present/conflict')
		->and($r['steps']['conflict']['error'])->toBe('');

	// REQ-INV-003: a new adapter on the vacated switch port is proposed, never merged.
	$replaced = $r['steps']['replaced'];

	expect($replaced['nodes'][$r['old']])->toBe('missing/ok')
		->and($replaced['nodes'][$r['new']])->toBe('present/ok')
		->and($replaced['proposals'])->toBe(1);

	// REQ-INV-004, REQ-FAIL-001: output cut short, garbage, a failed run, or
	// an adapter port without a link changes nothing.
	foreach (['truncate' => 'parse', 'garbage' => 'parse', 'exit' => 'exit_status', 'no_link' => 'no_link'] as $mode => $error) {
		expect($r['steps'][$mode]['error'])->toBe($error, $mode)
			->and($r['steps'][$mode]['nodes'])->toBe($replaced['nodes'], $mode)
			->and($r['steps'][$mode]['ports'])->toBe($replaced['ports'], $mode)
			->and($r['steps'][$mode]['proposals'])->toBe(1, $mode);
	}

	// REQ-FAIL-003: a failed sweep loses no counter row, leaves every reading
	// and its time as they were, and gives each row it tried an error.
	$failedReads = function (string $step) use ($r): array {
		['before' => $before, 'after' => $after] = $r['steps'][$step];
		$errors                                  = [];

		expect($before)->not->toBe([], $step)
			->and(array_column($before, 'reading'))->toBe(array_column($after, 'reading'), $step)
			->and(array_keys($after))->toBe(array_keys($before), $step);

		foreach ($after as $key => $row) {
			expect($row['attempted'])->toBe($row['error'] !== '', $step . ' ' . $key);

			if ($row['attempted']) {
				$kind                = str_starts_with($key, '0x0002c90300a') ? 'switch' : 'adapter';
				$errors[$kind][$key] = $row['error'];
			}
		}

		return $errors;
	};
	$adapterRows = count(array_filter(array_keys($r['steps']['no_sm']['before']), static fn (string $key): bool => !str_starts_with($key, '0x0002c90300a')));

	// REQ-FAIL-001: a missing tool shows in the health state, is named, and
	// changes no record.
	expect($r['steps']['missing_ibnetdiscover']['error'])->toBe('not_runnable')
		->and($r['steps']['missing_ibnetdiscover']['nodes'])->toBe($replaced['nodes'])
		->and($r['steps']['missing_ibnetdiscover']['ports'])->toBe($replaced['ports'])
		->and($r['steps']['missing_ibnetdiscover']['links'])->toBe($replaced['links'])
		->and($r['steps']['missing_ibnetdiscover']['health']['status'])->toBe('fail')
		->and($r['steps']['missing_perfquery']['health'])->toBe(['status' => 'warn', 'sweeps_failed' => true])
		->and($r['steps']['missing_perfquery']['error'])->toBe('')
		->and($r['steps']['missing_perfquery']['nodes'])->toBe($replaced['nodes'])
		->and($r['steps']['missing_perfquery']['ports'])->toBe($replaced['ports'])
		->and($r['steps']['missing_perfquery']['links'])->toBe($replaced['links']);

	$errors = $failedReads('missing_perfquery');
	$switchRows = array_values(array_filter(array_keys($r['steps']['missing_perfquery']['before']), static fn (string $key): bool => str_starts_with($key, '0x0002c90300a') && str_ends_with($key, ':basic')));
	expect(array_keys($errors['switch']))->toBe($switchRows)
		->and(array_unique(array_values($errors['switch'])))->toBe(['not_runnable'])
		->and(array_unique(array_values($errors['adapter'])))->toBe(['not_runnable'])
		->and($errors['adapter'])->toHaveCount($adapterRows)
		->and($r['steps']['tools_back']['health']['sweeps_failed'])->toBeFalse()
		->and(array_unique(array_column($r['steps']['tools_back']['after'], 'error')))->toBe(['']);

	// REQ-FAIL-001, REQ-FAIL-003: without a subnet manager every record stays
	// and no link reads as up. An adapter has no LID to query; the switch
	// sweep stops at its failure budget. All of it recovers.
	$noSm = $r['steps']['no_sm'];
	expect($noSm['error'])->toBe('')
		->and($noSm['health'])->toBe(['status' => 'warn', 'sweeps_failed' => true])
		->and($noSm['nodes'])->toBe($replaced['nodes'])
		->and($noSm['ports'])->toBe($replaced['ports'])
		->and($noSm['conditions'])->not->toHaveKeys(['up', 'below_best'])
		->and($noSm['conditions']['unknown'])->toBeGreaterThan(0)
		->and($r['steps']['sm_back']['conditions'])->toBe($r['steps']['tools_back']['conditions'])
		->and($r['steps']['sm_back']['conditions']['up'])->toBeGreaterThan(0)
		->and($r['steps']['sm_back']['health']['sweeps_failed'])->toBeFalse()
		->and($r['steps']['sm_back']['links'])->toBe($replaced['links'])
		->and($r['steps']['sm_back']['samples'])->toBe($replaced['samples']);

	$errors = $failedReads('no_sm');
	expect(array_unique(array_values($errors['switch'])))->toBe(['exit_status'])
		->and(array_unique(array_values($errors['adapter'])))->toBe(['config'])
		->and($errors['adapter'])->toHaveCount($adapterRows);

	// The port went down between the two tools, or no line could be read: no
	// link state changes.
	foreach (['silent' => 'no_link', 'local' => 'no_link', 'unreadable' => 'parse'] as $mode => $error) {
		expect($r['steps']['links_' . $mode]['links_error'])->toBe($error, $mode)
			->and($r['steps']['links_' . $mode]['error'])->toBe('', $mode)
			->and($r['steps']['links_' . $mode]['links'])->toBe($replaced['links'], $mode);
	}

	// A description that imitates the tool output skips only the lines it
	// appears in: the adapter's two ports, and the switch port facing it.
	expect($r['steps']['hostile']['error'])->toBe('')
		->and($r['steps']['hostile']['links_error'])->toBe('')
		->and($r['steps']['hostile']['links_skipped'])->toBe(3)
		->and($r['steps']['hostile']['kept'])->toBeTrue();
});

it('migrates a version 1 sample table to version 2 and keeps its rows', function () {
	lifecycle('install');
	lifecycle('seed');
	lifecycle('drop_v2_columns');
	lifecycle('seed_sample');
	lifecycle('set_schema', '1');

	$state = lifecycle('upgrade');
	$sample = lifecycle('sample')['result'];

	expect($state['result'])->toBeTrue()
		->and($state['schema'])->toEqual('3')
		->and($state['columns'])->toContain('previous_at', 'rates', 'reset', 'discontinuities', 'discontinuity_at')
		->and($state['tables']['plugin_fabric_node'])->toBe(1)
		->and($sample)->toMatchArray([
			'port_number'       => '1',
			'counter_group'     => 'basic',
			'observed_at'       => '100',
			'attempted_at'      => '110',
			'backend'           => 'diags',
			'cap_mask'          => '7',
			'cap_mask2'         => '8',
			'counters'          => '{"PortXmitData":"123","PortRcvData":"456"}',
			'error'             => '',
			'previous_at'       => '0',
			'rates'             => '',
			'reset'             => '',
			'discontinuities'   => '0',
			'discontinuity_at'  => '0',
		]);
});

it('upgrades a schema 2 (main) install to schema 3 idempotently, keeping fabrics and nodes', function () {
	lifecycle('install');
	lifecycle('seed');
	lifecycle('make_schema_2');
	lifecycle('set_schema', '2');
	lifecycle('set_version', '0.1.0');

	$before = lifecycle('state');
	expect($before['fabric_columns'])->not->toContain('ufm_url')
		->and(array_keys($before['tables']))->not->toContain('plugin_fabric_secret');

	$first = lifecycle('upgrade');
	expect($first['result'])->toBeTrue()
		->and($first['schema'])->toEqual('3')
		->and($first['plugin']['version'])->toEqual(FABRIC_VERSION)
		->and($first['fabric_columns'])->toContain('ufm_url', 'ufm_ca_file', 'ufm_spki_pin', 'ufm_credential_id')
		->and(array_keys($first['tables']))->toBe(FABRIC_TABLES)
		->and($first['tracked'])->toBe(FABRIC_TABLES)
		->and(array_keys($first['hooks']))->toBe(FABRIC_HOOKS)
		->and($first['tables'])->toBe(FABRIC_SEEDED);

	$second = lifecycle('upgrade');
	expect($second['result'])->toBeTrue()
		->and($second['schema'])->toEqual('3')
		->and($second['tables'])->toBe(FABRIC_SEEDED)
		->and($second['tracked'])->toBe(FABRIC_TABLES)
		->and($second['hooks'])->toBe($first['hooks']);
});

it('imports the Cacti objects once, keeps them on a reinstall, and keeps them but not its query file on uninstall', function () {
	$installed = lifecycle('install')['objects'];

	expect($installed)->toBe(['host_template' => 1, 'snmp_query' => 1, 'data_template' => 5, 'graph_template' => 5, 'rrd_items' => 27, 'query_file' => true, 'version' => '1']);

	// A template version change imports again, over the same objects.
	lifecycle('set_setting', 'fabric_templates_version=0');
	$upgraded = lifecycle('upgrade');

	expect($upgraded['result'])->toBeTrue()
		->and($upgraded['objects'])->toBe($installed);

	$removed = lifecycle('uninstall')['objects'];

	expect($removed['query_file'])->toBeFalse()
		->and($removed['host_template'])->toBe(1)
		->and($removed['data_template'])->toBe(5);

	expect(lifecycle('install')['objects'])->toBe($installed);
});

it('preserves old grants and resolves the three roles through Cacti including groups', function () {
	lifecycle('install');
	lifecycle('enable');
	$roles = lifecycle('operator_roles')['result'];
	expect($roles['ids_preserved'])->toBeTrue()
		->and($roles['viewer_grants'])->toBe([$roles['expected_view']])
		->and($roles['hook_enabled'])->toBe(1)
		->and($roles['viewer'])->toBe([true, false, false])
		->and($roles['operator'])->toBe([true, true, false])
		->and($roles['admin'])->toBe([true, true, true])
		->and($roles['revoked'])->toBe([false, false, false])
		->and($roles['group_operator'])->toBe([true, true, false])
		->and($roles['disabled_group'])->toBe([false, false, false])
		->and($roles['first_request']['viewer'])->toBe([[true, true, true], [true, false, true], [false, false, true]])
		->and($roles['first_request']['operator'])->toBe([[true, true, true], [true, true, true], [false, false, true]])
		->and($roles['first_request']['admin'])->toBe([[true, true, true], [true, true, true], [false, true, true]])
		->and($roles['first_request']['revoked'])->toBe([false, false, false])
		->and($roles['disabled_user'])->toBe([false, false, false]);
});
