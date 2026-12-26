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

/*
 * Drive the plugin lifecycle through Cacti's own plugin API in a fresh PHP
 * process, the way plugins.php and cli/plugin_manage.php do, and print the
 * resulting state as JSON. Used by tests/integration. Disposable databases
 * only.
 *
 *   php plugins/fabric/tests/bin/lifecycle.php <action> [argument]
 */

chdir(dirname(__DIR__, 4));

require('./include/cli_check.php');
require_once($config['base_path'] . '/lib/plugins.php');
require_once($config['base_path'] . '/lib/poller.php');

if (getenv('FABRIC_TEST_DATABASE') !== 'disposable') {
	fwrite(STDERR, "Set FABRIC_TEST_DATABASE=disposable\n");
	exit(2);
}

$action   = isset($argv[1]) ? $argv[1] : 'state';
$argument = isset($argv[2]) ? $argv[2] : '';
$result   = null;

ob_start();

switch ($action) {
	case 'reset':
		api_plugin_uninstall('fabric');

		foreach (db_fetch_assoc("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'plugin\\_fabric\\_%'") as $row) {
			db_execute('DROP TABLE `' . $row['t'] . '`');
		}

		db_execute("DELETE FROM settings WHERE name LIKE 'fabric\\_%'");
		db_execute("DELETE FROM plugin_db_changes WHERE plugin = 'fabric'");

		// The settings that record the query file as the plugin's are gone,
		// so the file goes too; the templates stay, as on a real site.
		if (is_file($config['base_path'] . '/resource/script_server/fabric_ports.xml')) {
			unlink($config['base_path'] . '/resource/script_server/fabric_ports.xml');
		}

		break;
	case 'install':
		api_plugin_install('fabric');

		break;
	case 'enable':
		api_plugin_enable('fabric');

		break;
	case 'disable':
		api_plugin_disable('fabric');

		break;
	case 'uninstall':
		api_plugin_uninstall('fabric');

		break;
	case 'upgrade':
		include_once($config['base_path'] . '/plugins/fabric/setup.php');
		$result = plugin_fabric_upgrade();

		break;
	case 'migrate_through':
		// Stop after the given migration, as an upgrade killed part way would.
		include_once($config['base_path'] . '/plugins/fabric/setup.php');
		fabric_boot();
		$result = (new \Somethingwithproof\Fabric\Schema(false))->migrate((int) $argument);

		break;
	case 'set_version':
		db_execute_prepared("UPDATE plugin_config SET version = ? WHERE directory = 'fabric'", array($argument));

		break;
	case 'set_schema':
		db_execute_prepared("REPLACE INTO settings (name, value) VALUES ('fabric_schema_version', ?)", array($argument));

		break;
	case 'set_setting':
		list($name, $value) = explode('=', $argument, 2);
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array($name, $value));

		break;
	case 'drop_registrations':
		// What a failed hook registration on an earlier request leaves.
		db_execute("DELETE FROM plugin_hooks WHERE name = 'fabric'");
		db_execute("DELETE FROM plugin_realms WHERE plugin = 'fabric'");

		break;
	case 'drop_hook':
		db_execute_prepared("DELETE FROM plugin_hooks WHERE name = 'fabric' AND hook = ?", array($argument));

		break;
	case 'drop_v2_columns':
		// A version 1 database: the sample table before migration 2.
		foreach (array('previous_at', 'rates', 'reset', 'discontinuities', 'discontinuity_at') as $column) {
			db_execute('ALTER TABLE plugin_fabric_sample DROP COLUMN `' . $column . '`');
		}

		break;
	case 'make_schema_2':
		// A version 2 (main) database: fabric table without UFM columns and no secret table.
		foreach (array('ufm_url', 'ufm_ca_file', 'ufm_spki_pin', 'ufm_credential_id') as $column) {
			db_execute('ALTER TABLE plugin_fabric_fabric DROP COLUMN `' . $column . '`');
		}
		db_execute("ALTER TABLE plugin_fabric_fabric MODIFY COLUMN `adapter` varchar(32) NOT NULL DEFAULT ''");
		db_execute('DROP TABLE IF EXISTS plugin_fabric_secret');
		db_execute("DELETE FROM plugin_db_changes WHERE plugin = 'fabric' AND `table` = 'plugin_fabric_secret'");

		break;
	case 'drop_table':
		db_execute('DROP TABLE IF EXISTS `' . preg_replace('/[^a-z_]/', '', $argument) . '`');

		break;
	case 'seed':
		// A fabric and a node, so table drops and keeps are visible.
		db_execute("INSERT INTO plugin_fabric_fabric (name, backend, poller_id, sweep_interval, adapter, adapter_port, admin_state) VALUES ('seed', 'diags', 1, 300, 'mlx5_0', 1, 'enabled')");
		db_execute_prepared("INSERT INTO plugin_fabric_node (fabric_id, guid, node_type, presence, identity) VALUES (?, '0x0002c90300a00000', 'switch', 'present', 'ok')", array(db_fetch_insert_id()));

		break;
	case 'seed_sample':
		$nodeId = (int) db_fetch_cell_prepared("SELECT id FROM plugin_fabric_node WHERE guid = ?", array('0x0002c90300a00000'));
		db_execute_prepared("INSERT INTO plugin_fabric_sample (node_id, port_number, counter_group, observed_at, attempted_at, backend, cap_mask, cap_mask2, counters, error) VALUES (?, 1, 'basic', 100, 110, 'diags', 7, 8, ?, '')", array($nodeId, '{"PortXmitData":"123","PortRcvData":"456"}'));

		break;
	case 'sample':
		$result = db_fetch_row_prepared("SELECT node_id, port_number, counter_group, observed_at, attempted_at, backend, cap_mask, cap_mask2, counters, error, previous_at, rates, reset, discontinuities, discontinuity_at FROM plugin_fabric_sample WHERE port_number = 1 LIMIT 1", array());

		break;
	case 'sweep_flow':
	case 'change_flow':
		// A whole sweep against MariaDB through the real repositories and
		// the production process runner, with fake tools in a scratch
		// directory (REQ-TEST-002): import, a below-best link, an identity
		// conflict, a replaced adapter, and broken output that must leave
		// the inventory as it was (REQ-INV-001 to REQ-INV-004).
		include_once($config['base_path'] . '/plugins/fabric/setup.php');
		fabric_boot();
		require_once($config['base_path'] . '/plugins/fabric/tests/support/FabricGenerator.php');
		require_once($config['base_path'] . '/plugins/fabric/tests/support/FakeTools.php');
		require_once($config['base_path'] . '/plugins/fabric/tests/support/Scratch.php');

		$scratch = new \Somethingwithproof\Fabric\Tests\Scratch();

		try {
			$result = $action === 'sweep_flow' ? fabric_sweep_flow($scratch->dir) : fabric_change_flow($scratch->dir);
		} finally {
			$scratch->remove();
		}

		break;
	case 'remote_poller':
		// A fabric left on a remote poller, as an older row or a direct
		// write could hold: the manual sweep refuses it and logs why.
		db_execute("INSERT INTO plugin_fabric_fabric (name, backend, poller_id, sweep_interval, adapter, adapter_port, admin_state) VALUES ('remote', 'diags', 2, 300, 'mlx5_0', 1, 'enabled')");
		$remote  = (int) db_fetch_insert_id();
		$logfile = read_config_option('path_cactilog');
		$logfile = $logfile !== '' ? $logfile : $config['base_path'] . '/log/cacti.log';
		$before  = is_file($logfile) ? (int) filesize($logfile) : 0;
		$process = proc_open(array(PHP_BINARY, $config['base_path'] . '/plugins/fabric/fabric_sweep.php', '--fabric=' . $remote, '--force'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $config['base_path']);
		$stdout  = stream_get_contents($pipes[1]);
		$stderr  = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$status  = proc_close($process);
		$logged  = is_file($logfile) ? (string) file_get_contents($logfile, false, null, $before) : '';
		$result  = array(
			'status' => $status,
			'stderr' => trim((string) $stderr),
			'stdout' => trim((string) $stdout),
			'logged' => strpos($logged, 'Fabric ' . $remote . ' was not swept: assigned to poller 2, not this poller (1)') !== false,
			'health' => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_fabric_health WHERE fabric_id = ?', array($remote)),
		);

		break;
	case 'uninstall_unbooted':
		// What core does on uninstall when fabric_boot() refuses: the PHP 8.0
		// fallback, then core drops whatever is still tracked.
		include_once($config['base_path'] . '/plugins/fabric/include/unbooted-uninstall.php');
		fabric_uninstall_unbooted();
		api_plugin_db_changes_remove('fabric');
		api_plugin_remove_hooks('fabric');
		api_plugin_remove_realms('fabric');
		db_execute("DELETE FROM plugin_config WHERE directory = 'fabric'");

		break;
	case 'repair_as_viewer':
		// A viewer opens a plugin page after the realm rows went missing.
		db_execute("DELETE FROM user_auth WHERE username = 'fabricviewer'");
		db_execute("INSERT INTO user_auth (username, password, realm, full_name, enabled) VALUES ('fabricviewer', '', 0, 'viewer', 'on')");
		$viewer = (int) db_fetch_insert_id();
		db_execute("DELETE FROM plugin_realms WHERE plugin = 'fabric'");
		db_execute("DELETE FROM plugin_hooks WHERE name = 'fabric'");
		$_SESSION['sess_user_id'] = $viewer;
		db_execute("REPLACE INTO settings (name, value) VALUES ('admin_user', '0')");
		include_once($config['base_path'] . '/plugins/fabric/setup.php');
		plugin_fabric_upgrade();
		$result = array('viewer_realms' => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = ?', array($viewer)));
		db_execute("REPLACE INTO settings (name, value) VALUES ('admin_user', '1')");

		break;
	case 'operator_roles':
		include(__DIR__ . '/operator-roles.php');

		break;
	case 'state':
		break;
	default:
		fwrite(STDERR, "Unknown action $action\n");
		exit(2);
}

$output = ob_get_clean();

/**
 * @return array<string, mixed>
 */
function fabric_sweep_flow(string $dir): array {
	$G       = \Somethingwithproof\Fabric\Tests\FabricGenerator::class;
	$clock   = new \Somethingwithproof\Fabric\FixedClock(1800000000);
	$fabrics = new \Somethingwithproof\Fabric\FabricRepository(false, $clock);
	$nodes   = new \Somethingwithproof\Fabric\NodeRepository(false);
	$health  = new \Somethingwithproof\Fabric\FabricHealthRepository(false);

	db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array('fabric_tool_dir', $dir));
	$settings = (new \Somethingwithproof\Fabric\SettingsRepository(false))->load();
	$id       = $fabrics->save(new \Somethingwithproof\Fabric\Fabric(0, 'flow', \Somethingwithproof\Fabric\Backend::Diags, 1, 300, 'mlx5_0', 1, \Somethingwithproof\Fabric\AdminState::Enabled));
	// The scratch tool directory belongs to the test account, not root.
	$sweep    = new \Somethingwithproof\Fabric\Sweep(false, $clock, new \Somethingwithproof\Fabric\ProcRunner(), $settings, 1, true, posix_geteuid());

	$gen = $G::forCas(4);
	$gen->degrade($G::CA_BASE, 1, '1X', 'EDR', '4X', '');

	$state = function () use ($id, $nodes, $health) {
		$rows = array();

		foreach ($nodes->forFabric($id) ?? array() as $node) {
			$rows[$node->guid->text] = $node->presence->value . '/' . $node->identity->value;
		}

		ksort($rows);
		$h = $health->find($id) ?? array();

		return array(
			'nodes'     => $rows,
			'ports'     => (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_fabric_port'),
			'error'     => (string) ($h['discovery_error'] ?? ''),
			'links'     => array_column(db_fetch_assoc('SELECT link_condition, COUNT(*) AS n FROM (SELECT IF(logical_state = \'\', \'unknown\', logical_state) AS link_condition FROM plugin_fabric_port) AS t GROUP BY link_condition ORDER BY link_condition'), 'n', 'link_condition'),
			'samples'   => (int) db_fetch_cell("SELECT COUNT(*) FROM plugin_fabric_sample WHERE error = ''"),
			'proposals' => (int) db_fetch_cell("SELECT COUNT(*) FROM plugin_fabric_relink WHERE state = 'proposed'"),
		);
	};

	// Each counter row of a node the sweep may read: its error, whether this
	// moment's sweep attempted it, and the reading it holds.
	$readings = function () use ($clock) {
		$rows = array();

		foreach (db_fetch_assoc("SELECT n.guid, s.port_number, s.counter_group, s.error, s.attempted_at, s.observed_at, s.counters, s.rates FROM plugin_fabric_sample AS s INNER JOIN plugin_fabric_node AS n ON n.id = s.node_id WHERE n.presence = 'present' AND n.identity = 'ok' ORDER BY n.guid, s.port_number, s.counter_group") as $row) {
			$rows[$row['guid'] . ':' . $row['port_number'] . ':' . $row['counter_group']] = array(
				'error'     => $row['error'],
				'attempted' => (int) $row['attempted_at'] === $clock->now(),
				'reading'   => array((int) $row['observed_at'], $row['counters'], $row['rates']),
			);
		}

		return $rows;
	};

	$verdict = function () use ($clock, $fabrics, $nodes, $health, $settings, $id) {
		$report = (new \Somethingwithproof\Fabric\HealthEvaluator(
			$fabrics,
			$nodes,
			$health,
			new \Somethingwithproof\Fabric\NodeSweepRepository(false),
			new \Somethingwithproof\Fabric\RelinkRepository(false, $clock),
			new \Somethingwithproof\Fabric\SampleRepository(false),
			$clock,
			new \Somethingwithproof\Fabric\MaintMaintenance(),
			$settings,
			new \Somethingwithproof\Fabric\Schema(false),
		))->evaluate();
		$row = array_column($report['fabrics'], null, 'id')[$id];

		return array('status' => $row['status'], 'sweeps_failed' => $row['nodes_sweep_failed'] > 0);
	};

	$steps = array();

	// 1. First import.
	\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen);
	$swept           = $sweep->forFabric($id, null, true);
	$steps['import'] = $state() + array('swept' => $swept);

	$below = 0;

	foreach ($nodes->forFabric($id) ?? array() as $node) {
		foreach ($nodes->ports($node->id) ?? array() as $port) {
			if ((new \Somethingwithproof\Fabric\LinkStateEvaluator())->evaluate($port->link) === \Somethingwithproof\Fabric\LinkCondition::BelowBest) {
				$below++;
			}
		}
	}

	$steps['import']['below_best'] = $below;

	// 2. The third adapter reports another device ID: a conflict.
	$clock->advance(600);
	$conflicted                         = $G::CA_BASE + (2 << 4);
	$gen->nodes[$conflicted]['devid']   = 0x1021;
	\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen);
	$sweep->forFabric($id, null, true);
	$steps['conflict'] = $state();

	// 3. The second adapter is replaced by a new card on the same switch port.
	$clock->advance(600);
	$old = $G::CA_BASE + (1 << 4);
	$new = $G::CA_BASE + (9 << 4);
	$gen->nodes[$new]     = array('desc' => 'node0001 HCA-1 new') + $gen->nodes[$old];
	$gen->nodes[$new]['sysimg'] = $new;
	$gen->portGuids[$new] = array(1 => $new + 1, 2 => $new + 2);
	$gen->portLids[$new]  = $gen->portLids[$old];
	[$sg, $sp]            = $gen->links[$old . ':1'];
	unset($gen->nodes[$old], $gen->portGuids[$old], $gen->portLids[$old], $gen->links[$old . ':1'], $gen->state[$old . ':1'], $gen->state[$old . ':2']);
	$gen->link($new, 1, $sg, $sp);
	$gen->state[$new . ':2'] = array('width' => '', 'speed' => '', 'logical' => 'Down', 'phys' => 'Polling', 'couldWidth' => '', 'couldSpeed' => '');
	\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen);
	$sweep->forFabric($id, null, true);
	$steps['replaced'] = $state();

	// 4. Broken outputs change nothing.
	foreach (array('truncate', 'garbage', 'exit') as $mode) {
		$clock->advance(600);
		\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen, array('ibnetdiscover' => $mode));
		$sweep->forFabric($id, null, true);
		$steps[$mode] = $state();
	}

	// A tool is missing from its directory: discovery fails and nothing
	// changes; without perfquery no counter reads as current.
	foreach (array('ibnetdiscover', 'perfquery') as $tool) {
		$clock->advance(600);
		\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen);
		unlink($dir . '/' . $tool);
		$before = $readings();
		$sweep->forFabric($id, null, true);
		$steps['missing_' . $tool] = $state() + array('health' => $verdict(), 'before' => $before, 'after' => $readings());
	}

	// No subnet manager configured the fabric, as after a power cut
	// (tests/fixtures/ibsim/no-sm): discovery works, links stay in
	// Initialize, adapters have no LID, and LID routed queries fail. Then
	// the subnet manager is back. A good sweep comes first, so no error
	// left by the missing tool can pass for one of this outage.
	$unmanaged = unserialize(serialize($gen));

	foreach ($unmanaged->state as $key => $link) {
		if ($link['logical'] === 'Active') {
			$unmanaged->state[$key]['logical'] = 'Initialize';
		}
	}

	foreach ($unmanaged->portLids as $guid => $lids) {
		$unmanaged->portLids[$guid] = array_fill_keys(array_keys($lids), 0);
	}

	$dead = array();

	foreach ($unmanaged->nodes as $node) {
		if ($node['type'] === 'switch') {
			$dead[$node['lid']] = array('mode' => 'exit');
		}
	}

	foreach (array('tools_back' => array($gen, array()), 'no_sm' => array($unmanaged, array('perfquery' => $dead)), 'sm_back' => array($gen, array())) as $step => [$fabric, $scenario]) {
		$clock->advance(600);
		\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $fabric, $scenario);
		$before = $readings();
		$sweep->forFabric($id, null, true);
		$conditions = array();

		foreach ($nodes->forFabric($id) ?? array() as $node) {
			if ($node->presence !== \Somethingwithproof\Fabric\Presence::Present) {
				continue;
			}

			foreach ($nodes->ports($node->id) ?? array() as $port) {
				// As the pages do: an old reading, such as the conflicted
				// node's, is not the port's state.
				$current                = (new \Somethingwithproof\Fabric\FreshnessEvaluator($clock))->evaluate($port->linkObservedAt, 300)->usable();
				$condition              = $current ? (new \Somethingwithproof\Fabric\LinkStateEvaluator())->evaluate($port->link)->value : 'unknown';
				$conditions[$condition] = ($conditions[$condition] ?? 0) + 1;
			}
		}

		$steps[$step] = $state() + array('conditions' => $conditions, 'health' => $verdict(), 'before' => $before, 'after' => $readings());
	}

	// The poller's own adapter port has no link: ibnetdiscover exits 0 and
	// prints the local node alone (tests/fixtures/ibsim/no-link). That is no
	// view of the fabric, so nothing in the inventory changes.
	$clock->advance(600);
	$alone        = $G::forCas(1);
	$alone->nodes = array($G::CA_BASE => $alone->nodes[$G::CA_BASE]);
	$alone->links = array();
	\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $alone);
	$sweep->forFabric($id, null, true);
	$steps['no_link'] = $state();

	// The port goes down after discovery: iblinkinfo then prints nothing, or
	// the local node alone, and exits 0. Or no line of it can be read. The
	// link states stay as they were.
	foreach (array('silent', 'local', 'unreadable') as $mode) {
		$clock->advance(600);
		\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen, array('iblinkinfo' => $mode));
		$sweep->forFabric($id, null, true);
		$steps['links_' . $mode] = $state() + array('links_error' => (string) (($health->find($id) ?? array())['links_error'] ?? ''));
	}

	// 5. An adapter description imitates a whole iblinkinfo port line. Its
	// own lines are skipped and counted; the rest of the fabric is applied
	// and that adapter keeps its last link states.
	$clock->advance(600);
	$hostile    = $G::CA_BASE + (3 << 4);
	$hostileRow = $nodes->find((int) db_fetch_cell_prepared('SELECT id FROM plugin_fabric_node WHERE fabric_id = ? AND guid = ?', array($id, sprintf('0x%016x', $hostile))));
	$keptBefore = db_fetch_assoc_prepared('SELECT port_number, presence, logical_state FROM plugin_fabric_port WHERE node_id = ? ORDER BY port_number', array($hostileRow !== null ? $hostileRow->id : 0));
	$gen->nodes[$hostile]['desc'] = 'x" 9    9[  ] ==( 4X      25.78125 Gbps Active/  LinkUp)==>  0x0002c90300b99999      9    9[  ] "y';
	\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen);
	$sweep->forFabric($id, null, true);
	$h                = $health->find($id) ?? array();
	$steps['hostile'] = $state() + array(
		'links_error'   => (string) ($h['links_error'] ?? ''),
		'links_skipped' => (int) ($h['links_skipped'] ?? -1),
		'kept'          => db_fetch_assoc_prepared('SELECT port_number, presence, logical_state FROM plugin_fabric_port WHERE node_id = ? ORDER BY port_number', array($hostileRow !== null ? $hostileRow->id : 0)) === $keptBefore && $keptBefore !== array(),
	);

	$calls = \Somethingwithproof\Fabric\Tests\FakeTools::calls($dir);

	return array(
		'steps'        => $steps,
		'tools'        => array_values(array_unique(array_column($calls, 'tool'))),
		'resets'       => count(array_filter($calls, static fn (array $c): bool => array_intersect($c['argv'], array('-r', '-R', '-k', '-K')) !== array())),
		'conflicted'   => sprintf('0x%016x', $conflicted),
		'old'          => sprintf('0x%016x', $old),
		'new'          => sprintf('0x%016x', $new),
	);
}

/**
 * What happens to a working fabric (REQ-FAIL-002): a node reboots, a link
 * between two switches goes down and comes back, and a switch is replaced.
 *
 * @return array<string, mixed>
 */
function fabric_change_flow(string $dir): array {
	$G       = \Somethingwithproof\Fabric\Tests\FabricGenerator::class;
	$clock   = new \Somethingwithproof\Fabric\FixedClock(1800000000);
	$fabrics = new \Somethingwithproof\Fabric\FabricRepository(false, $clock);
	$health  = new \Somethingwithproof\Fabric\FabricHealthRepository(false);

	db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array('fabric_tool_dir', $dir));
	$settings = (new \Somethingwithproof\Fabric\SettingsRepository(false))->load();
	$id       = $fabrics->save(new \Somethingwithproof\Fabric\Fabric(0, 'change', \Somethingwithproof\Fabric\Backend::Diags, 1, 300, 'mlx5_0', 1, \Somethingwithproof\Fabric\AdminState::Enabled));
	$sweep    = new \Somethingwithproof\Fabric\Sweep(false, $clock, new \Somethingwithproof\Fabric\ProcRunner(), $settings, 1, true, posix_geteuid());

	// Two leaf switches with two links between them, two adapters on each.
	$gen   = $G::forCas(4, 2);
	$leaf0 = $G::SWITCH_BASE;
	$leaf1 = $G::SWITCH_BASE + 1;
	$gen->link($leaf0, 30, $leaf1, 30);

	$run = function () use ($dir, $gen, $clock, $sweep, $health, $id) {
		$clock->advance(600);
		\Somethingwithproof\Fabric\Tests\FakeTools::install($dir, $gen);
		$sweep->forFabric($id, null, true);

		$nodes = array();
		$ports = array();

		foreach (db_fetch_assoc_prepared('SELECT id, guid, presence, identity FROM plugin_fabric_node WHERE fabric_id = ? ORDER BY guid', array($id)) as $row) {
			$nodes[$row['guid']] = array('id' => (int) $row['id'], 'state' => $row['presence'] . '/' . $row['identity']);
		}

		foreach (db_fetch_assoc_prepared('SELECT p.first_seen, n.guid, p.port_number, p.presence, p.logical_state FROM plugin_fabric_port p INNER JOIN plugin_fabric_node n ON n.id = p.node_id WHERE n.fabric_id = ? ORDER BY n.guid, p.port_number', array($id)) as $row) {
			$ports[$row['guid'] . ':' . $row['port_number']] = array('since' => (int) $row['first_seen'], 'state' => $row['presence'] . '/' . $row['logical_state']);
		}

		$h = $health->find($id) ?? array();

		return array(
			'nodes'     => $nodes,
			'ports'     => $ports,
			'errors'    => array((string) ($h['discovery_error'] ?? ''), (string) ($h['links_error'] ?? '')),
			'proposals' => db_fetch_assoc("SELECT o.guid AS old, n.guid AS new FROM plugin_fabric_relink r INNER JOIN plugin_fabric_node o ON o.id = r.old_node_id INNER JOIN plugin_fabric_node n ON n.id = r.new_node_id WHERE r.state = 'proposed'"),
		);
	};

	$steps = array('import' => $run());

	// 1. The third adapter's host reboots: it leaves the fabric and the
	// switch port facing it goes down. Then it is back.
	$host    = $G::CA_BASE + (2 << 4);
	$before  = clone $gen;
	[$sg, $sp] = $gen->links[$host . ':1'];
	unset($gen->nodes[$host], $gen->links[$host . ':1'], $gen->links[$sg . ':' . $sp], $gen->state[$sg . ':' . $sp]);
	$steps['rebooting'] = $run();
	$gen->nodes         = $before->nodes;
	$gen->links         = $before->links;
	$gen->state         = $before->state;
	$steps['rebooted']  = $run();

	// 2. One of the two links between the switches goes down and comes back.
	unset($gen->links[$leaf0 . ':30'], $gen->links[$leaf1 . ':30'], $gen->state[$leaf0 . ':30'], $gen->state[$leaf1 . ':30']);
	$steps['link_down'] = $run();
	$gen->link($leaf0, 30, $leaf1, 30);
	$steps['link_up'] = $run();

	// 3. The second switch is replaced: another GUID on the same cables.
	// Then that one is replaced too, but the swap outlasts a sweep.
	$swap = function (int $old, int $new, bool $slow, int $wait = 0) use ($gen, $run, $clock): array {
		$node  = $gen->nodes[$old];
		$links = array();

		foreach ($gen->links as $key => $remote) {
			[$g, $p] = explode(':', $key);

			if ((int) $g === $old) {
				$links[(int) $p] = $remote;
				$far             = $remote[0] . ':' . $remote[1];
				unset($gen->links[$key], $gen->state[$key], $gen->links[$far], $gen->state[$far]);
			}
		}

		unset($gen->nodes[$old]);
		$between = $slow ? $run() : array();
		$clock->advance($wait);

		$node['sysimg']   = $new;
		$node['port0']    = $new;
		$gen->nodes[$new] = $node;

		foreach ($links as $p => $remote) {
			$gen->link($new, $p, $remote[0], $remote[1]);
		}

		return array($between, $run());
	};

	$new  = $G::SWITCH_BASE + 9;
	$next = $G::SWITCH_BASE + 10;
	$last = $G::SWITCH_BASE + 11;

	[, $steps['switch_replaced']]                          = $swap($leaf1, $new, false);
	[$steps['switch_off'], $steps['switch_replaced_late']] = $swap($new, $next, true);
	// A month later another switch on those cables is not a replacement.
	[, $steps['switch_much_later']]                        = $swap($next, $last, true, 31 * 86400);

	return array(
		'steps'  => $steps,
		'host'   => sprintf('0x%016x', $host),
		'leaf0'  => sprintf('0x%016x', $leaf0),
		'leaf1'  => sprintf('0x%016x', $leaf1),
		'new'    => sprintf('0x%016x', $new),
		'next'   => sprintf('0x%016x', $next),
		'last'   => sprintf('0x%016x', $last),
		'facing' => sprintf('0x%016x:%d', $sg, $sp),
	);
}

$tables = array();

foreach (db_fetch_assoc("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'plugin\\_fabric\\_%' ORDER BY TABLE_NAME") as $row) {
	$tables[$row['t']] = (int) db_fetch_cell('SELECT COUNT(*) FROM `' . $row['t'] . '`');
}

print json_encode(array(
	'result'  => $result,
	'output'  => $output,
	'plugin'  => db_fetch_row("SELECT status, version FROM plugin_config WHERE directory = 'fabric'"),
	'schema'  => db_fetch_cell("SELECT value FROM settings WHERE name = 'fabric_schema_version'"),
	'hooks'   => array_column(db_fetch_assoc("SELECT hook, status FROM plugin_hooks WHERE name = 'fabric' ORDER BY hook"), 'status', 'hook'),
	'realms'  => array_column(db_fetch_assoc("SELECT file, display FROM plugin_realms WHERE plugin = 'fabric' ORDER BY file"), 'display', 'file'),
	'admin'   => (int) db_fetch_cell("SELECT COUNT(*) FROM user_auth_realm AS uar INNER JOIN plugin_realms AS pr ON pr.id + 100 = uar.realm_id WHERE pr.plugin = 'fabric' AND uar.user_id = 1"),
	'tracked' => array_column(db_fetch_assoc("SELECT `table` FROM plugin_db_changes WHERE plugin = 'fabric' AND method = 'create' ORDER BY `table`"), 'table'),
	'tables'         => $tables,
	'columns'        => array_column(db_fetch_assoc("SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'plugin_fabric_sample' ORDER BY ORDINAL_POSITION"), 'c'),
	'fabric_columns' => array_column(db_fetch_assoc("SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'plugin_fabric_fabric' ORDER BY ORDINAL_POSITION"), 'c'),
	// The shipped Cacti objects, counted by name, so a duplicate shows.
	'objects' => array(
		'host_template'  => (int) db_fetch_cell("SELECT COUNT(*) FROM host_template WHERE name = 'Fabric Node'"),
		'snmp_query'     => (int) db_fetch_cell("SELECT COUNT(*) FROM snmp_query WHERE name = 'Fabric Port'"),
		'data_template'  => (int) db_fetch_cell("SELECT COUNT(*) FROM data_template WHERE name LIKE 'Fabric Port %'"),
		'graph_template' => (int) db_fetch_cell("SELECT COUNT(*) FROM graph_templates WHERE name LIKE 'Fabric Port %'"),
		'rrd_items'      => (int) db_fetch_cell("SELECT COUNT(*) FROM data_template_rrd AS r INNER JOIN data_template AS t ON t.id = r.data_template_id WHERE t.name LIKE 'Fabric Port %' AND r.local_data_id = 0"),
		'query_file'     => is_file($config['base_path'] . '/resource/script_server/fabric_ports.xml'),
		'version'        => db_fetch_cell("SELECT value FROM settings WHERE name = 'fabric_templates_version'"),
	),
), JSON_PRETTY_PRINT) . PHP_EOL;
