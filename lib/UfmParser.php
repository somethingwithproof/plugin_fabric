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

namespace Somethingwithproof\Fabric;

/**
 * Parses NVIDIA UFM REST JSON responses (resources/ports and
 * monitoring/session/0/data) into the plugin's shared Topology, LinkReport,
 * and Counters models so UFM and infiniband-diags feed the same tables.
 */
final class UfmParser {
	/** A GUID and port number that cannot identify one endpoint. */
	private const AMBIGUOUS = -1;

	/** Counter map constant for UfmParser. */
	private const COUNTER_MAP = [
		'Infiniband_MBOut'               => 'PortXmitData',
		'Infiniband_MBIn'                => 'PortRcvData',
		'Infiniband_PckOut'              => 'PortXmitPkts',
		'Infiniband_PckIn'               => 'PortRcvPkts',
		'Infiniband_SymbolErrors'        => 'SymbolErrorCounter',
		'Infiniband_LinkRecovers'        => 'LinkErrorRecoveryCounter',
		'Infiniband_LinkDowned'          => 'LinkDownedCounter',
		'Infiniband_RcvErrors'           => 'PortRcvErrors',
		'Infiniband_RcvRemotePhysErrors' => 'PortRcvRemotePhysicalErrors',
		'Infiniband_RcvSwRelayErrors'    => 'PortRcvSwitchRelayErrors',
		'Infiniband_XmtDiscards'         => 'PortXmitDiscards',
		'Infiniband_XmtConstraintErrors' => 'PortXmitConstraintErrors',
		'Infiniband_RcvConstraintErrors' => 'PortRcvConstraintErrors',
		'Infiniband_LinkIntegrityErrors' => 'LocalLinkIntegrityErrors',
		'Infiniband_ExcBufOverrunErrors' => 'ExcessiveBufferOverrunErrors',
		'Infiniband_VL15Dropped'         => 'VL15Dropped',
		'Infiniband_XmitWait'            => 'PortXmitWait',
	];

	/**
	 * Check whether any port item in a UFM /resources/ports payload lacks an
	 * explicit system_type or node_type field and would benefit from system
	 * metadata resolution.
	 *
	 * @param array<array-key, mixed> $payload
	 * @return bool
	 */
	public function needsSystemTypes(array $payload): bool {
		$items = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : $payload;

		if (!array_is_list($items)) {
			return false;
		}

		foreach ($items as $item) {
			if (is_array($item) && self::str($item, 'system_type') === '' && self::str($item, 'node_type') === '') {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parse UFM /ufmRest/resources/systems response into a map of canonical
	 * system GUID => NodeType.
	 *
	 * @param array<array-key, mixed> $payload
	 * @return array<string, NodeType>
	 */
	public function parseSystemTypes(array $payload): array {
		$items = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : $payload;

		if (!array_is_list($items)) {
			return [];
		}

		$types = [];

		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}

			$rawGuid = self::str($item, 'guid');

			if ($rawGuid === '') {
				$rawGuid = self::str($item, 'system_guid');
			}

			if ($rawGuid === '') {
				$rawGuid = self::str($item, 'name');
			}

			$guid = Guid::tryFromString($rawGuid);
			$type = self::str($item, 'type');

			if ($guid !== null && $type !== '') {
				$types[$guid->text] = self::nodeType($type);
			}
		}

		return $types;
	}

	/**
	 * Parse UFM /ufmRest/resources/ports response (paged envelope or raw list)
	 * into a Topology and LinkReport.
	 *
	 * @param array<array-key, mixed> $payload
	 * @param array<string, NodeType> $systemTypes optional canonical system GUID => NodeType map
	 *
	 * @return array{topology: Topology, links: LinkReport}
	 *
	 * @throws ParseFailure
	 */
	public function parsePorts(array $payload, array $systemTypes = []): array {
		$items = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : $payload;

		if (!array_is_list($items)) {
			throw ParseFailure::at(0, 'UFM ports payload is not a list');
		}

		/** @var array<string, array{guid: Guid, sysimgGuid: Guid, type: NodeType, desc: string, lid: int, ports: array<int, TopologyPort>, maxPort: int}> $nodes */
		$nodes     = [];
		$ports     = [];
		$addresses = [];

		foreach ($items as $index => $item) {
			if (!is_array($item)) {
				throw ParseFailure::at($index + 1, 'UFM port entry is not an object');
			}

			$rawSysGuid = self::str($item, 'systemID');
			$rawGuid    = self::str($item, 'guid');
			$sysGuid    = Guid::tryFromString($rawSysGuid !== '' ? $rawSysGuid : $rawGuid);
			$portNum    = self::int($item, 'number');

			if ($sysGuid === null || $portNum < 1 || $portNum > PortRef::MAX_PORT) {
				continue;
			}

			$rawType     = self::str($item, 'system_type');
			$rawNodeType = self::str($item, 'node_type');

			if ($rawType !== '') {
				$nodeType = self::nodeType($rawType);
			} elseif ($rawNodeType !== '') {
				$nodeType = self::nodeType($rawNodeType);
			} elseif (isset($systemTypes[$sysGuid->text])) {
				$nodeType = $systemTypes[$sysGuid->text];
			} else {
				$nodeType = NodeType::Adapter;
			}

			$rawDesc  = self::str($item, 'system_name');
			$desc     = self::cleanDesc($rawDesc !== '' ? $rawDesc : self::str($item, 'description'));
			$lid      = max(0, self::int($item, 'lid'));
			$portGuid = ($rawGuid !== '' ? Guid::tryFromString($rawGuid) : null) ?? $sysGuid;

			// Switches group all ports under systemID; HCAs on a multi-HCA host
			// can share systemID and port number 1, so key non-switch nodes by
			// explicit node_guid when present, otherwise by their distinct guid.
			if ($nodeType === NodeType::Switch) {
				$nodeGuid = $sysGuid;
			} else {
				$rawNodeGuid = self::str($item, 'node_guid');
				$nodeGuid    = ($rawNodeGuid !== '' ? Guid::tryFromString($rawNodeGuid) : null) ?? $portGuid;
			}

			if (!isset($nodes[$nodeGuid->text])) {
				$nodes[$nodeGuid->text] = [
					'guid'       => $nodeGuid,
					'sysimgGuid' => $sysGuid,
					'type'       => $nodeType,
					'desc'       => $desc,
					'lid'        => $nodeType === NodeType::Switch ? $lid : 0,
					'ports'      => [],
					'maxPort'    => 0,
				];
			}

			$nodes[$nodeGuid->text]['maxPort'] = max($nodes[$nodeGuid->text]['maxPort'], $portNum);

			$activeWidth = LinkWidth::fromText(self::str($item, 'active_width'));
			$activeSpeed = self::parseSpeed(self::str($item, 'active_speed'));

			$rawPeerGuid = self::str($item, 'peer_node_guid');
			$peerGuid    = Guid::tryFromString($rawPeerGuid !== '' ? $rawPeerGuid : self::str($item, 'peer_guid'));
			$peerPort    = self::parsePeerPort($item);
			$hasPeer     = $peerGuid !== null && $peerPort !== null;

			$port = new TopologyPort(
				number: $portNum,
				portGuid: $portGuid,
				lid: $lid,
				remote: $hasPeer ? new PortRef($peerGuid, $peerPort) : null,
				width: $activeWidth,
				speed: $activeSpeed,
			);
			$nodes[$nodeGuid->text]['ports'][$portNum] = $port;
			$ports[$index] = [$portGuid, $port, $item, $nodeGuid];

			// A peer may name the node GUID or the port GUID. A shared
			// system ID is not an alias for the HCAs on that host.
			foreach (array_unique([$nodeGuid->text, $portGuid->text]) as $guid) {
				$key = $guid . ':' . $portNum;
				$addresses[$key] = isset($addresses[$key]) ? self::AMBIGUOUS : $index;
			}
		}

		// Count claims even for addresses outside this response. Two
		// different ports cannot both be connected to the same endpoint.
		$peers   = [];
		$claimed = [];

		foreach ($ports as $index => [$portGuid, $port, $item, $nodeGuid]) {
			$claims = self::peerClaims($item, $port->remote, $addresses);
			$unique = $addresses[$nodeGuid->text . ':' . $port->number] === $index
				&& $addresses[$portGuid->text . ':' . $port->number] === $index;
			$peers[$index] = $unique && $port->remote !== null && count($claims) === 1
				? array_key_first($claims) : self::AMBIGUOUS;

			foreach ($claims as $peer => $_) {
				$claimed[$peer] = isset($claimed[$peer]) ? self::AMBIGUOUS : $index;
			}
		}

		$records = [];

		foreach ($ports as $index => [$portGuid, $port, $item]) {
			$peer   = $peers[$index];
			$remote = [];

			if (is_string($peer) && $claimed[$peer] === $index && !isset($claimed[$index])
				&& !array_key_exists('supported_width', $item) && !array_key_exists('supported_speed', $item)) {
				// Preserve the legacy enabled-only comparison for a lone endpoint.
				$remote = $item;
			} elseif (is_int($peer) && $peer !== $index && ($peers[$peer] ?? null) === $index
				&& ($claimed[$index] ?? null) === $peer && ($claimed[$peer] ?? null) === $index) {
				$remote = $ports[$peer][2];
			}

			// Enabled-only payloads still establish what the link can do.
			// Support alone never establishes what the operator enabled.
			$bestWidth = self::common(
				$item['supported_width'] ?? $item['enabled_width'] ?? null,
				$remote['supported_width'] ?? $remote['enabled_width'] ?? null,
				LinkWidth::fromText(...),
			);
			$bestSpeed = self::common(
				$item['supported_speed'] ?? $item['enabled_speed'] ?? null,
				$remote['supported_speed'] ?? $remote['enabled_speed'] ?? null,
				self::parseSpeed(...),
			);

			$records[] = new LinkRecord(
				portGuid: $portGuid,
				lid: $port->lid,
				port: $port->number,
				remotePortGuid: $port->remote?->node,
				remotePort: $port->remote?->port,
				link: new LinkState(
					logical: LogicalState::fromText(self::str($item, 'logical_state')),
					physical: PhysState::fromText(self::str($item, 'physical_state')),
					activeWidth: $port->width,
					activeSpeed: $port->speed,
					bestWidth: $bestWidth,
					bestSpeed: $bestSpeed,
					enabledWidth: self::common($item['enabled_width'] ?? null, $remote['enabled_width'] ?? null, LinkWidth::fromText(...)),
					enabledSpeed: self::common($item['enabled_speed'] ?? null, $remote['enabled_speed'] ?? null, self::parseSpeed(...)),
					hasPeer: $port->remote !== null,
				),
			);
		}

		$topologyNodes = [];

		foreach ($nodes as $guidText => $entry) {
			$topologyNodes[$guidText] = new TopologyNode(
				guid: $entry['guid'],
				type: $entry['type'],
				portCount: $entry['maxPort'],
				deviceId: 0,
				vendorId: 0,
				sysimgGuid: $entry['sysimgGuid'],
				port0Guid: $entry['type'] === NodeType::Switch ? $entry['guid'] : null,
				description: $entry['desc'],
				lid: $entry['lid'],
				ports: $entry['ports'],
			);
		}

		return [
			'topology' => new Topology($topologyNodes, null, []),
			'links'    => new LinkReport($records, []),
		];
	}

	/**
	 * Parse UFM /ufmRest/monitoring/session/0/data response into per-port Counters
	 * keyed by "<canonical_node_guid>:<port_number>".
	 *
	 * @param array<array-key, mixed> $payload
	 * @param array<string, string>   $portToNode optional map of "<port_guid>:<port>" or "<port_guid>" => canonical inventory node GUID
	 *
	 * @return array<string, Counters>
	 */
	public function parseSessionCounters(array $payload, array $portToNode = []): array {
		$out = [];

		foreach ($payload as $bucket) {
			if (!is_array($bucket)) {
				continue;
			}

			$ports = isset($bucket['Ports']) && is_array($bucket['Ports']) ? $bucket['Ports'] : $bucket;

			foreach ($ports as $portKey => $entry) {
				if (!is_array($entry)) {
					continue;
				}

				$ref = self::parsePortName(is_string($portKey) ? $portKey : self::str($entry, 'name'));

				if ($ref === null) {
					continue;
				}

				$stats = isset($entry['statistics']) && is_array($entry['statistics']) ? $entry['statistics'] : $entry;
				$vals  = [];

				foreach (self::COUNTER_MAP as $ufmName => $ibName) {
					if (!array_key_exists($ufmName, $stats)) {
						continue;
					}

					$raw = $stats[$ufmName];

					if ($raw === null) {
						$vals[$ibName] = null;
					} elseif (is_int($raw) && $raw >= 0) {
						$vals[$ibName] = (string) $raw;
					} elseif (is_string($raw) && preg_match('/^[0-9]{1,20}$/D', $raw) === 1) {
						$vals[$ibName] = $raw;
					}
				}

				if ($vals !== []) {
					$mappedNode = $portToNode[$ref->key()] ?? $portToNode[$ref->node->text] ?? null;
					$counterKey = $mappedNode !== null ? $mappedNode . ':' . $ref->port : $ref->key();

					$out[$counterKey] = new Counters(
						group: CounterGroup::Extended,
						lid: 0,
						port: $ref->port,
						capMask: Counters::CAP_EXT_WIDTH,
						capMask2: null,
						values: $vals,
					);
				}
			}
		}

		return $out;
	}

	/**
	 * Parse UFM cable-info or transceiver telemetry payload into optical DOM
	 * samples keyed by canonical port identifier.
	 *
	 * @param array<array-key, mixed> $payload decoded UFM cable-info JSON
	 *
	 * @return array<string, OpticalDomSample>
	 *
	 * @throws ParseFailure
	 */
	public function parseOpticalDom(array $payload): array {
		return (new OpticalDomParser())->parseUfmCableInfo($payload);
	}

	/**
	 * Parse port name.
	 *
	 * @param string $name
	 * @return ?PortRef
	 */
	private static function parsePortName(string $name): ?PortRef {
		if (preg_match('/^(?:0x)?([0-9A-Fa-f]{1,16})_([0-9]{1,3})$/D', trim($name), $m) !== 1) {
			return null;
		}

		$guid = Guid::tryFromString($m[1]);
		$port = (int) $m[2];

		if ($guid === null || $port < 1 || $port > PortRef::MAX_PORT) {
			return null;
		}

		return new PortRef($guid, $port);
	}

	/**
	 * @param array<array-key, mixed> $item
	 */
	private static function parsePeerPort(array $item): ?int {
		$direct = self::int($item, 'peer_port');

		if ($direct >= 1 && $direct <= PortRef::MAX_PORT) {
			return $direct;
		}

		$peer = self::str($item, 'peer');

		if (preg_match('/_([0-9]{1,3})$/', $peer, $m) === 1) {
			$port = (int) $m[1];

			return $port >= 1 && $port <= PortRef::MAX_PORT ? $port : null;
		}

		return null;
	}

	/**
	 * Node type.
	 *
	 * @param string $raw
	 * @return NodeType
	 */
	private static function nodeType(string $raw): NodeType {
		$lower = strtolower(trim($raw));

		return match (true) {
			str_contains($lower, 'switch') => NodeType::Switch,
			str_contains($lower, 'router') => NodeType::Router,
			default                        => NodeType::Adapter,
		};
	}

	/**
	 * Count aliases for the same row once. If the fields disagree, every
	 * endpoint named by this row remains contested.
	 *
	 * @param array<array-key, mixed> $item
	 * @param array<string, int> $addresses
	 * @return array<int|string, true> Row indexes or addresses outside this response.
	 */
	private static function peerClaims(array $item, ?PortRef $peer, array $addresses): array {
		$named = self::parsePortName(self::str($item, 'peer'));
		$keys  = [];

		if ($named !== null) {
			$keys[] = $named->key();
		}

		if ($peer !== null) {
			$keys[] = $peer->key();
		}

		// An unavailable node GUID must not erase an explicit port GUID.
		$guid = Guid::tryFromString(self::str($item, 'peer_guid'));
		$port = $peer->port ?? self::parsePeerPort($item);

		if ($guid !== null && $port !== null) {
			$keys[] = $guid->text . ':' . $port;
		}

		$claims = [];

		foreach ($keys as $key) {
			$claims[$addresses[$key] ?? $key] = true;
		}

		return $claims;
	}

	/**
	 * Decode a UFM per-lane speed string in either name form ("EDR", "HDR")
	 * or rate form ("25.0 Gbps", "14.0 Gbps", "25.78125 Gbps").
	 *
	 * @param string $raw
	 * @return ?LinkSpeed
	 */
	private static function parseSpeed(string $raw): ?LinkSpeed {
		$trimmed = trim($raw);

		if ($trimmed === '') {
			return null;
		}

		$named = LinkSpeed::fromName($trimmed);

		if ($named !== null) {
			return $named;
		}

		$exact = LinkSpeed::fromRate($trimmed);

		if ($exact !== null) {
			return $exact;
		}

		$normalized = strtolower((string) preg_replace('/\s+/', ' ', $trimmed));

		return match ($normalized) {
			'2.5 gbps'                  => LinkSpeed::Sdr,
			'5 gbps', '5.0 gbps'        => LinkSpeed::Ddr,
			'10 gbps', '10.0 gbps'      => LinkSpeed::Qdr,
			'10.3125 gbps', 'fdr10'     => LinkSpeed::Fdr10,
			'14 gbps', '14.0 gbps'      => LinkSpeed::Fdr,
			'25 gbps', '25.0 gbps'      => LinkSpeed::Edr,
			'50 gbps', '50.0 gbps'      => LinkSpeed::Hdr,
			'100 gbps', '100.0 gbps'    => LinkSpeed::Ndr,
			'200 gbps', '200.0 gbps'    => LinkSpeed::Xdr,
			default                     => null,
		};
	}

	/**
	 * Intersect before ranking. The lower of two maxima may not be a
	 * capability the other endpoint offers.
	 *
	 * @template T of LinkWidth|LinkSpeed
	 * @param \Closure(string): ?T $parse
	 * @return ?T
	 */
	private static function common(mixed $local, mixed $remote, \Closure $parse): LinkWidth|LinkSpeed|null {
		$sets = [];

		foreach ([$local, $remote] as $raw) {
			$set = [];

			foreach (is_array($raw) ? $raw : [$raw] as $entry) {
				$value = is_string($entry) ? $parse($entry) : null;

				if ($value !== null) {
					$set[$value instanceof LinkWidth ? $value->lanes() : $value->rank()] = $value;
				}
			}

			$sets[] = $set;
		}

		$common = array_intersect_key($sets[0], $sets[1]);

		return $common === [] ? null : $common[max(array_keys($common))];
	}

	/**
	 * Clean desc.
	 *
	 * @param string $value
	 * @return string
	 */
	private static function cleanDesc(string $value): string {
		$clean = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value);

		return substr(trim(is_string($clean) ? $clean : ''), 0, 64);
	}

	/**
	 * @param array<array-key, mixed> $row
	 */
	private static function str(array $row, string $key): string {
		$value = $row[$key] ?? '';

		return is_scalar($value) ? trim((string) $value) : '';
	}

	/**
	 * @param array<array-key, mixed> $row
	 */
	private static function int(array $row, string $key): int {
		$value = $row[$key] ?? 0;

		return is_numeric($value) ? (int) $value : 0;
	}
}
