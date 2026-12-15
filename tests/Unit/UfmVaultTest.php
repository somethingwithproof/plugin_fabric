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

use Somethingwithproof\Fabric\CredentialError;
use Somethingwithproof\Fabric\CredentialRepository;
use Somethingwithproof\Fabric\LinkCondition;
use Somethingwithproof\Fabric\LinkSpeed;
use Somethingwithproof\Fabric\LinkStateEvaluator;
use Somethingwithproof\Fabric\LinkWidth;
use Somethingwithproof\Fabric\NodeType;
use Somethingwithproof\Fabric\Secret;
use Somethingwithproof\Fabric\UfmClient;
use Somethingwithproof\Fabric\UfmEndpoint;
use Somethingwithproof\Fabric\UfmHttpResponse;
use Somethingwithproof\Fabric\UfmHttpTransport;
use Somethingwithproof\Fabric\UfmParser;
use Somethingwithproof\Fabric\UfmSocketTransport;
use Somethingwithproof\Fabric\UfmTransportError;
use Somethingwithproof\Fabric\Vault;
use Somethingwithproof\Fabric\VaultKey;

it('encrypts and decrypts UFM secrets with AES-256-GCM and binds AAD to credential ID and purpose', function () {
	$key   = VaultKey::fromBytes(random_bytes(32));
	$vault = new Vault($key);

	$entry = $vault->encrypt(new Secret('ufm-token-value-123'), 7, CredentialRepository::PURPOSE);

	expect(strlen($entry->nonce))->toBe(Vault::NONCE_BYTES)
		->and(strlen($entry->tag))->toBe(Vault::TAG_BYTES)
		->and($entry->keyId)->toBe($key->id())
		->and($vault->decrypt($entry, 7, CredentialRepository::PURPOSE)->reveal())->toBe('ufm-token-value-123');

	// Cross-credential replay must fail GCM authentication.
	expect(fn () => $vault->decrypt($entry, 8, CredentialRepository::PURPOSE))->toThrow(CredentialError::class);

	// Wrong key fails cleanly.
	$other = new Vault(VaultKey::fromBytes(random_bytes(32)));
	expect(fn () => $other->decrypt($entry, 7, CredentialRepository::PURPOSE))->toThrow(CredentialError::class);
});

it('redacts Secret and VaultKey in debug info and refuses serialization', function () {
	$secret = new Secret('super-secret-ufm-token');
	$key    = VaultKey::fromBytes(random_bytes(32));

	expect($secret->__debugInfo())->toBe(['value' => '[redacted]'])
		->and((string) $secret)->toBe('[redacted]')
		->and($key->__debugInfo())->toBe(['key' => '[redacted]'])
		->and(fn () => serialize($secret))->toThrow(LogicException::class)
		->and(fn () => serialize($key))->toThrow(LogicException::class);
});

it('loads 64-hex vault keys from secure keyfiles and rejects 32-char ASCII passphrases', function () {
	$scratch = new Somethingwithproof\Fabric\Tests\Scratch();

	try {
		$dir = (string) realpath($scratch->dir);
		chmod($dir, 0700);
		$scratch->file('vault.key', bin2hex(random_bytes(32)) . "\n", 0600);
		$scratch->file('pass.key', str_repeat('A', 32), 0600);
		$scratch->file('open.key', bin2hex(random_bytes(32)) . "\n", 0644);
		$good = $dir . '/vault.key';
		$pass = $dir . '/pass.key';
		$open = $dir . '/open.key';

		$loaded = VaultKey::fromFile($good);
		expect(strlen($loaded->bytes()))->toBe(32)
			->and(strlen($loaded->id()))->toBe(16);

		expect(fn () => VaultKey::fromFile($pass))->toThrow(CredentialError::class)
			->and(fn () => VaultKey::fromFile($open))->toThrow(CredentialError::class);
	} finally {
		$scratch->remove();
	}
});

it('enforces HTTPS-only UFM endpoints and rejects embedded credentials or query strings', function () {
	$ep = UfmEndpoint::parse('https://ufm.example.org:8443/prefix/');

	expect($ep)->not->toBeNull()
		->and($ep?->socketAddress())->toBe('tls://ufm.example.org:8443')
		->and($ep?->hostHeader())->toBe('ufm.example.org:8443')
		->and($ep?->basePath)->toBe('/prefix')
		->and(UfmEndpoint::parse('http://ufm.example.org'))->toBeNull()
		->and(UfmEndpoint::parse('https://user:pass@ufm.example.org'))->toBeNull()
		->and(UfmEndpoint::parse('https://ufm.example.org/path?x=1'))->toBeNull()
		->and(UfmEndpoint::parse('http://127.0.0.1:8080', true)?->socketAddress())->toBe('tcp://127.0.0.1:8080');
});

it('enforces GET-only allowlisted paths on UfmClient and parses UFM ports and session counters', function () {
	$captured = [];
	$stub     = new class ($captured) implements UfmHttpTransport {
		/** @var array<int, array{path: string, auth: string}> */
		public array $calls = [];

		/** @param array<int, mixed> $unused */
		public function __construct(array &$unused) {
		}

		public function get(UfmEndpoint $endpoint, string $path, array $query, array $headers, float $deadline, ?string $caFile = null, ?string $spkiPin = null): UfmHttpResponse {
			$this->calls[] = ['path' => $path, 'auth' => $headers['Authorization'] ?? ''];

			if (str_ends_with($path, '/resources/ports')) {
				return new UfmHttpResponse(200, [], (string) json_encode([
					'data' => [
						[
							'systemID'       => '0002c90300a00000',
							'guid'           => '0002c90300a00000',
							'system_type'    => 'switch',
							'system_name'    => 'spine-sw-01',
							'number'         => 1,
							'lid'            => 10,
							'logical_state'  => 'Active',
							'physical_state' => 'LinkUp',
							'active_width'   => '1x',
							'active_speed'   => 'EDR',
							'enabled_width'  => ['1x', '2x', '4x'],
							'enabled_speed'  => ['EDR'],
							'peer_node_guid' => '0002c90300b00010',
							'peer'           => '0002c90300b00010_1',
						],
					],
				]));
			}

			return new UfmHttpResponse(200, [], (string) json_encode([
				'2026-11-27 00:00:00' => [
					'Ports' => [
						'0002c90300a00000_1' => [
							'statistics' => [
								'Infiniband_MBOut'        => 123456,
								'Infiniband_MBIn'         => '789012',
								'Infiniband_SymbolErrors' => 2,
								'Infiniband_XmitWait'     => 15,
							],
						],
					],
				],
			]));
		}
	};

	$endpoint = UfmEndpoint::parse('https://ufm.example.org');
	assert($endpoint !== null);

	$client = new UfmClient($stub, $endpoint, CredentialRepository::AUTH_TOKEN, '', new Secret('tok123'));

	// Non-allowlisted path is refused before transport is touched.
	expect(fn () => $client->getJson('/ufmRest/monitoring/start', [], microtime(true) + 10.0))
		->toThrow(UfmTransportError::class);

	$portsPayload    = $client->fetchPorts(microtime(true) + 10.0);
	$countersPayload = $client->fetchSessionCounters(microtime(true) + 10.0);

	expect($stub->calls[0]['path'])->toBe('/ufmRestV3/resources/ports')
		->and($stub->calls[0]['auth'])->toBe('Basic tok123')
		->and($stub->calls[1]['path'])->toBe('/ufmRestV3/monitoring/session/0/data');

	$parser = new UfmParser();
	$parsed = $parser->parsePorts($portsPayload);

	expect($parsed['topology']->nodes)->toHaveKey('0x0002c90300a00000')
		->and($parsed['topology']->nodes['0x0002c90300a00000']->type)->toBe(NodeType::Switch)
		->and($parsed['links']->records)->toHaveCount(1)
		->and((new LinkStateEvaluator())->evaluate($parsed['links']->records[0]->link))->toBe(LinkCondition::Degraded);

	$counters = $parser->parseSessionCounters($countersPayload);
	expect($counters)->toHaveKey('0x0002c90300a00000:1')
		->and($counters['0x0002c90300a00000:1']->values['PortXmitData'])->toBe('123456')
		->and($counters['0x0002c90300a00000:1']->values['PortRcvData'])->toBe('789012')
		->and($counters['0x0002c90300a00000:1']->values['SymbolErrorCounter'])->toBe('2');
});

it('compares UFM capabilities at both ends of the link', function (array $local, array $remote, LinkCondition $expected) {
	$common = [
		'logical_state' => 'Active', 'active_width' => '1x', 'active_speed' => 'EDR',
		'supported_width' => ['1x', '4x'], 'enabled_width' => ['1x', '4x'],
		'supported_speed' => ['EDR', 'HDR'], 'enabled_speed' => ['EDR', 'HDR'],
	];
	$ports = [
		$local + ['guid' => 'aa', 'number' => 7, 'peer_node_guid' => 'bb', 'peer_guid' => 'bc', 'peer' => 'bc_1'] + $common,
		$remote + ['guid' => 'bc', 'node_guid' => 'bb', 'number' => 1, 'peer_node_guid' => 'aa', 'peer_port' => 7] + $common,
	];
	$records = (new UfmParser())->parsePorts($ports)['links']->records;
	expect($records)->toHaveCount(2);

	foreach ($records as $record) {
		$link = $record->link;
		expect((new LinkStateEvaluator())->evaluate($link))->toBe($expected)
			->and($link->bestWidth)->toBe(LinkWidth::X4)
			->and($link->bestSpeed)->toBe(LinkSpeed::Hdr);
	}
})->with([
	'one end limits both dimensions' => [[], ['enabled_width' => '1X', 'enabled_speed' => '25.0 Gbps'], LinkCondition::Limited],
	'only width is limited'          => [[], ['enabled_width' => '1X'], LinkCondition::Degraded],
	'missing enabled width'          => [['enabled_width' => null], [], LinkCondition::BelowBest],
	'missing enabled speed'          => [[], ['enabled_speed' => []], LinkCondition::BelowBest],
	'both ends enable full speed'    => [[], ['enabled_speed' => ['25.0 Gbps', '50.0 Gbps']], LinkCondition::Degraded],
]);

it('uses the intersection of UFM capability sets even when the smaller maximum is not shared', function () {
	$common = ['logical_state' => 'Active', 'active_width' => '1x', 'active_speed' => 'EDR', 'number' => 1];
	$ports = [
		['guid' => 'aa', 'peer_guid' => 'bb', 'peer' => 'bb_1', 'supported_width' => ['1x', '4x'], 'supported_speed' => ['EDR', 'NDR']] + $common,
		['guid' => 'bb', 'peer_guid' => 'aa', 'peer' => 'aa_1', 'supported_width' => ['1X', '2X'], 'supported_speed' => ['25.0 Gbps', 'HDR']] + $common,
	];

	foreach ((new UfmParser())->parsePorts($ports)['links']->records as $record) {
		expect((new LinkStateEvaluator())->evaluate($record->link))->toBe(LinkCondition::Up)
			->and($record->link->enabledWidth)->toBeNull()
			->and($record->link->enabledSpeed)->toBeNull();
	}
});

it('withholds a UFM downgrade when peer identities conflict', function (array $change, bool $duplicate) {
	$common = [
		'number' => 1, 'logical_state' => 'Active', 'active_width' => '1x', 'active_speed' => 'EDR',
		'enabled_width' => ['1x', '4x'], 'enabled_speed' => ['EDR'],
	];
	$ports = [
		['guid' => 'aa', 'peer_node_guid' => 'bb', 'peer' => 'bb_1'] + $common,
		$change + ['guid' => 'bb', 'peer_node_guid' => 'aa', 'peer' => 'aa_1'] + $common,
	];
	if ($duplicate) {
		$ports[] = $ports[1];
	}

	foreach ((new UfmParser())->parsePorts($ports)['links']->records as $record) {
		expect((new LinkStateEvaluator())->evaluate($record->link))->toBe(LinkCondition::Unknown);
	}
})->with([
	'duplicate endpoint'    => [[], true],
	'peer points elsewhere' => [['peer_node_guid' => 'cc', 'peer' => 'cc_1'], false],
	'conflicting port'      => [['peer_port' => 2], false],
	'conflicting GUID'      => [['peer_guid' => 'cc'], false],
	'same absent peer'      => [['guid' => 'cc', 'peer_node_guid' => 'bb', 'peer' => 'bb_1'], false],
	'same local address'    => [['guid' => 'aa', 'peer_node_guid' => 'cc', 'peer' => 'cc_1'], false],
]);

it('keeps endpoints contested when a third UFM row gives conflicting peer identifiers', function (array $claim) {
	$common = [
		'number' => 1, 'logical_state' => 'Active', 'active_width' => '1x', 'active_speed' => 'EDR',
		'enabled_width' => ['1x', '4x'], 'enabled_speed' => ['EDR'],
	];
	$ports = [
		['guid' => 'aa', 'peer_node_guid' => 'bb', 'peer' => 'bb_1'] + $common,
		['guid' => 'bb', 'peer_node_guid' => 'aa', 'peer' => 'aa_1'] + $common,
		['guid' => 'cc'] + $claim + $common,
	];

	foreach ((new UfmParser())->parsePorts($ports)['links']->records as $record) {
		expect((new LinkStateEvaluator())->evaluate($record->link))->toBe(LinkCondition::Unknown);
	}
})->with([
	'node GUID' => [['peer_node_guid' => 'bb', 'peer_guid' => 'dd', 'peer_port' => 1]],
	'port GUID' => [['peer_node_guid' => 'dd', 'peer_guid' => 'bb', 'peer_port' => 1]],
	'named port' => [['peer_node_guid' => 'bb', 'peer' => 'bb_1', 'peer_port' => 2]],
	'direct port' => [['peer_node_guid' => 'bb', 'peer' => 'bb_2', 'peer_port' => 1]],
	'unavailable node GUID' => [['peer_node_guid' => 'N/A', 'peer_guid' => 'bb', 'peer_port' => 1, 'peer' => 'dd_1']],
]);

it('rejects ambiguous UFM endpoints even when the other GUID is unique', function (string $shared, string $unique) {
	$common = [
		'number' => 1, 'peer_port' => 1, 'logical_state' => 'Active', 'active_width' => '1x', 'active_speed' => 'EDR',
		'enabled_width' => ['1x', '4x'], 'enabled_speed' => ['EDR'],
	];
	$ports = [
		[$shared => 'aa', $unique => 'ac', 'peer_guid' => 'bb'] + $common,
		[$shared => 'aa', $unique => 'ad', 'peer_guid' => 'cc'] + $common,
		['guid' => 'bb', 'peer_guid' => 'ac'] + $common,
		['guid' => 'cc', 'peer_guid' => 'ad'] + $common,
	];
	$records = (new UfmParser())->parsePorts($ports)['links']->records;
	expect($records)->toHaveCount(4);

	foreach ($records as $record) {
		expect((new LinkStateEvaluator())->evaluate($record->link))->toBe(LinkCondition::Unknown);
	}
})->with([
	'shared node and port number' => ['node_guid', 'guid'],
	'shared port GUID and number' => ['guid', 'node_guid'],
]);

it('requires a peer row to establish common UFM support', function (array $supported) {
	$port = $supported + [
		'guid' => 'aa', 'number' => 1, 'peer_guid' => 'bb', 'peer_port' => 1,
		'logical_state' => 'Active', 'active_width' => '1x', 'active_speed' => 'EDR',
		'enabled_width' => ['1x', '4x'], 'enabled_speed' => ['EDR'],
	];
	$link = (new UfmParser())->parsePorts([$port])['links']->records[0]->link;

	expect($link->bestWidth)->toBeNull()
		->and($link->bestSpeed)->toBeNull()
		->and((new LinkStateEvaluator())->evaluate($link))->toBe(LinkCondition::Unknown);
})->with([
	'width reported' => [['supported_width' => ['1x', '4x']]],
	'speed reported' => [['supported_speed' => ['EDR', 'HDR']]],
]);

it('normalizes SPKI SHA-256 pins in base64 and hex forms and rejects invalid pins', function () {
	$raw = random_bytes(32);

	expect(UfmSocketTransport::normalizeSpkiPin('sha256/' . base64_encode($raw)))->toBe($raw)
		->and(UfmSocketTransport::normalizeSpkiPin(bin2hex($raw)))->toBe($raw)
		->and(UfmSocketTransport::normalizeSpkiPin('sha256/not-valid'))->toBeNull()
		->and(UfmSocketTransport::normalizeSpkiPin('short'))->toBeNull();
});

it('handles UFM multi-HCA nodes, systems metadata, rate-form speeds, disconnected ports, and port-to-node counter mapping', function () {
	$parser = new UfmParser();

	// 1. Multi-HCA host sharing systemID and port number 1 keeps both HCAs.
	// 2. Switch port with numeric tier=3 and no system_type resolves via systems metadata, never tier.
	// 3. Rate-form speeds ("25.0 Gbps", "14.0 Gbps") decode for LinkStateEvaluator.
	// 4. Disconnected adapter port retains TopologyPort identity with null remote.
	$systemTypes = $parser->parseSystemTypes([
		'data' => [
			['guid' => '0002c90300a00099', 'type' => 'switch'],
			['guid' => '0002c90300f00001', 'type' => 'host'],
		],
	]);

	$portsPayload = [
		'data' => [
			[
				'systemID'       => '0002c90300a00099',
				'guid'           => '0002c90300a00099',
				'tier'           => 3,
				'system_name'    => 'core-sw-01',
				'number'         => 1,
				'lid'            => 10,
				'logical_state'  => 'Active',
				'physical_state' => 'LinkUp',
				'active_width'   => '4x',
				'active_speed'   => '14.0 Gbps',
				'enabled_width'  => ['1x', '2x', '4x'],
				'enabled_speed'  => ['14.0 Gbps', '25.0 Gbps'],
				'peer_node_guid' => '0002c90300b00001',
				'peer'           => '0002c90300b00001_1',
			],
			[
				'systemID'       => '0002c90300f00001',
				'guid'           => '0002c90300b00001',
				'system_type'    => 'host',
				'system_name'    => 'gpu-node-01',
				'number'         => 1,
				'lid'            => 20,
				'logical_state'  => 'Active',
				'physical_state' => 'LinkUp',
				'active_width'   => '4x',
				'active_speed'   => '25.0 Gbps',
				'enabled_width'  => ['4x'],
				'enabled_speed'  => ['14.0 Gbps', '25.0 Gbps'],
				'peer_node_guid' => '0002c90300a00099',
				'peer'           => '0002c90300a00099_1',
			],
			[
				'systemID'       => '0002c90300f00001',
				'guid'           => '0002c90300b00002',
				'system_type'    => 'host',
				'system_name'    => 'gpu-node-01',
				'number'         => 1,
				'lid'            => 0,
				'logical_state'  => 'Down',
				'physical_state' => 'Polling',
				'active_width'   => null,
				'active_speed'   => null,
				'enabled_width'  => ['4x'],
				'enabled_speed'  => ['25.0 Gbps'],
				'peer_node_guid' => 'N/A',
				'peer'           => 'N/A',
			],
		],
	];

	expect($parser->needsSystemTypes($portsPayload))->toBeTrue();

	$parsed = $parser->parsePorts($portsPayload, $systemTypes);
	$nodes  = $parsed['topology']->nodes;
	$eval   = new LinkStateEvaluator();

	expect($nodes)->toHaveKey('0x0002c90300a00099')
		->and($nodes['0x0002c90300a00099']->type)->toBe(NodeType::Switch)
		->and($nodes)->toHaveKey('0x0002c90300b00001')
		->and($nodes)->toHaveKey('0x0002c90300b00002')
		->and($nodes['0x0002c90300b00001']->sysimgGuid?->text)->toBe('0x0002c90300f00001')
		->and($nodes['0x0002c90300b00002']->sysimgGuid?->text)->toBe('0x0002c90300f00001')
		->and($nodes['0x0002c90300b00002']->ports)->toHaveKey(1)
		->and($nodes['0x0002c90300b00002']->ports[1]->portGuid?->text)->toBe('0x0002c90300b00002')
		->and($nodes['0x0002c90300b00002']->ports[1]->remote)->toBeNull();

	// Rate-form active/enabled speeds evaluate as Degraded (14.0 < 25.0) and Up (25.0 == 25.0), not Unknown.
	expect($eval->evaluate($parsed['links']->records[0]->link))->toBe(LinkCondition::Degraded)
		->and($eval->evaluate($parsed['links']->records[1]->link))->toBe(LinkCondition::Up)
		->and($eval->evaluate($parsed['links']->records[2]->link))->toBe(LinkCondition::Down);

	// Disconnected adapter port retains port_guid on inventory import so LinkStateRepository matches its Down record.
	$GLOBALS['__fabric_db_exec']   = [];
	$GLOBALS['__fabric_db_fail']   = [];
	$GLOBALS['__fabric_in_tx']     = [];
	$GLOBALS['__fabric_insert_id'] = 0;
	$clock                         = new Somethingwithproof\Fabric\FixedClock(1800000000);
	$fabric                        = new Somethingwithproof\Fabric\Fabric(1, 'ufm0', Somethingwithproof\Fabric\Backend::Ufm, 1, 300, '', 0, Somethingwithproof\Fabric\AdminState::Enabled, 'https://ufm.example.org');

	$GLOBALS['__fabric_db_rows'] = [
		'FROM plugin_fabric_node WHERE fabric_id' => [],
	];
	$inv = (new Somethingwithproof\Fabric\InventoryRepository(false, $clock))->import($fabric, $parsed['topology']);
	expect($inv)->not->toBeNull()
		->and($inv?->added)->toBe(3);

	$portInserts = array_values(array_filter($GLOBALS['__fabric_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'INSERT INTO plugin_fabric_port')));
	$downPortRow = array_values(array_filter($portInserts, static fn (array $q): bool => ($q['params'][2] ?? '') === '0x0002c90300b00002'));
	expect($downPortRow)->toHaveCount(1)
		->and($downPortRow[0]['params'][4])->toBe('')
		->and($downPortRow[0]['params'][5])->toBe(0);

	$GLOBALS['__fabric_db_rows'] = [
		'FROM plugin_fabric_node WHERE fabric_id' => [
			['id' => 1, 'fabric_id' => 1, 'guid' => '0x0002c90300a00099', 'node_type' => 'switch', 'port_count' => 1, 'port0_guid' => '0x0002c90300a00099', 'presence' => 'present', 'identity' => 'ok', 'revision' => 1],
			['id' => 2, 'fabric_id' => 1, 'guid' => '0x0002c90300b00001', 'node_type' => 'ca', 'port_count' => 1, 'port0_guid' => '', 'presence' => 'present', 'identity' => 'ok', 'revision' => 1],
			['id' => 3, 'fabric_id' => 1, 'guid' => '0x0002c90300b00002', 'node_type' => 'ca', 'port_count' => 1, 'port0_guid' => '', 'presence' => 'present', 'identity' => 'ok', 'revision' => 1],
		],
		'FROM plugin_fabric_port' => [
			['node_id' => 2, 'port_number' => 1, 'port_guid' => '0x0002c90300b00001', 'presence' => 'present'],
			['node_id' => 3, 'port_number' => 1, 'port_guid' => '0x0002c90300b00002', 'presence' => 'present'],
		],
	];
	$unmatched = (new Somethingwithproof\Fabric\LinkStateRepository(false, $clock))->import($fabric, $parsed['links']);
	expect($unmatched)->toBe(0);

	// Port-to-node counter normalization resolves distinct port GUIDs to inventory node GUIDs.
	$sessionPayload = [
		'2026-11-27 00:00:00' => [
			'Ports' => [
				'0002c90300b00099_2' => [
					'statistics' => ['Infiniband_MBOut' => 42],
				],
				'0002c90300a00099_1' => [
					'statistics' => ['Infiniband_MBOut' => 99],
				],
			],
		],
	];

	$counters = $parser->parseSessionCounters($sessionPayload, [
		'0x0002c90300b00099:2' => '0x0002c90300f00001',
	]);

	expect($counters)->toHaveKey('0x0002c90300f00001:2')
		->and($counters['0x0002c90300f00001:2']->port)->toBe(2)
		->and($counters['0x0002c90300f00001:2']->values['PortXmitData'])->toBe('42')
		->and($counters)->toHaveKey('0x0002c90300a00099:1');
});
