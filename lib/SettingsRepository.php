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
 * Reads the plugin settings straight from Cacti's settings table.
 *
 * read_config_option() substitutes a form default for a setting that was
 * never saved, and only when the config_settings hook has run in this
 * request, which the poller does not do. Reading the rows keeps "never
 * saved" distinguishable from "saved empty", so Settings::fromRow() applies
 * the same defaults everywhere. A failed read also yields the defaults,
 * which keep the tables on uninstall.
 */
final class SettingsRepository {
	/**
	 * Construct a new SettingsRepository instance.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * Load settings, falling back to safe defaults if the query fails.
	 *
	 * @return Settings
	 */
	public function load(): Settings {
		return $this->tryLoad() ?? Settings::fromRow([]);
	}

	/**
	 * Read settings from Cacti's settings table, returning null when the query
	 * itself fails while preserving defaults for a successful read with missing
	 * rows.
	 *
	 * @return ?Settings
	 */
	public function tryLoad(): ?Settings {
		$placeholders = implode(', ', array_fill(0, count(Settings::NAMES), '?'));
		$rows         = Row::rows(db_fetch_assoc_prepared("SELECT name, value FROM settings WHERE name IN ($placeholders)", Settings::NAMES, true, $this->connection));

		if ($rows === null) {
			return null;
		}

		$row = [];

		foreach ($rows as $setting) {
			$row[Row::string($setting, 'name')] = $setting['value'] ?? null;
		}

		return Settings::fromRow($row);
	}
}
