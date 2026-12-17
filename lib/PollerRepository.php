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
 * Cacti's pollers, read for the fabric form. Read only.
 */
final class PollerRepository {
	/**
	 * Construct a new PollerRepository instance.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * @return array<int, string> poller id => name
	 */
	public function names(): array {
		return $this->tryNames() ?? [1 => 'Main Poller'];
	}

	/**
	 * Read registered Cacti pollers, returning null when the query fails.
	 *
	 * @return array<int, string>|null poller id => name
	 */
	public function tryNames(): ?array {
		$rows = Row::rows(db_fetch_assoc_prepared('SELECT id, name FROM poller ORDER BY id', [], true, $this->connection));

		if ($rows === null) {
			return null;
		}

		$out = [];

		foreach ($rows as $row) {
			$id = Row::int($row, 'id', 0, 1);

			if ($id > 0) {
				$out[$id] = Row::string($row, 'name');
			}
		}

		return $out === [] ? [1 => 'Main Poller'] : $out;
	}
}
