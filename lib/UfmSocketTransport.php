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
 * Read-only HTTP/1.1 GET transport over stream_socket_client().
 *
 * Enforces TLS peer and hostname verification by default, optional CA bundle
 * validation through SecureFile, optional SHA-256 SPKI pin verification, no
 * redirects, bounded header and body sizes, strict Content-Length framing,
 * and RFC 9112 chunked transfer decoding.
 */
final class UfmSocketTransport implements UfmHttpTransport {
	/** Maximum header bytes. */
	private const MAX_HEADER_BYTES = 65536;
	/** Maximum ca bytes. */
	private const MAX_CA_BYTES     = 1048576;

	/**
	 * Construct a new UfmSocketTransport instance.
	 *
	 * @param int $maxBytes
	 * @param float $connectTimeout
	 */
	public function __construct(
		private readonly int $maxBytes = 8388608,
		private readonly float $connectTimeout = 5.0,
	) {
	}

	/**
	 * Get.
	 *
	 * @param UfmEndpoint $endpoint
	 * @param string $path
	 * @param float $deadline
	 * @param ?string $caFile
	 * @param ?string $spkiPin
	 * @return UfmHttpResponse
	 * @throws UfmTransportError
	 */
	public function get(
		UfmEndpoint $endpoint,
		string $path,
		array $query,
		array $headers,
		float $deadline,
		?string $caFile = null,
		?string $spkiPin = null,
	): UfmHttpResponse {
		if (preg_match('#^(/[A-Za-z0-9._~-]+)+/?$#', $path) !== 1 || preg_match('#/(?:\.\.?)(?:/|$)#', $path) === 1) {
			throw new UfmTransportError('refused', 'invalid request path');
		}

		$normalizedPin = null;

		if ($spkiPin !== null && $spkiPin !== '') {
			$normalizedPin = self::normalizeSpkiPin($spkiPin);

			if ($normalizedPin === null) {
				throw new UfmTransportError('config', 'invalid SPKI pin format');
			}
		}

		$caPem = null;

		if ($caFile !== null && $caFile !== '') {
			try {
				$caPem = SecureFile::read($caFile, self::MAX_CA_BYTES, false);
			} catch (CredentialError $e) {
				throw new UfmTransportError('config', 'CA bundle rejected: ' . $e->getMessage());
			}

			if (!str_contains($caPem, '-----BEGIN CERTIFICATE-----')) {
				throw new UfmTransportError('config', 'CA bundle rejected: no PEM certificate found');
			}
		}

		$queryParts = [];

		foreach ($query as $name => $value) {
			$text = (string) $value;

			if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1 || preg_match('/^[A-Za-z0-9._-]+$/', $text) !== 1) {
				throw new UfmTransportError('refused', 'invalid query parameter');
			}

			$queryParts[] = $name . '=' . $text;
		}

		$target = $endpoint->basePath . $path . ($queryParts === [] ? '' : '?' . implode('&', $queryParts));
		$raw    = 'GET ' . $target . " HTTP/1.1\r\nHost: " . $endpoint->hostHeader() . "\r\nConnection: close\r\nAccept: application/json\r\n";

		foreach ($headers as $name => $value) {
			if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) !== 1 || preg_match('/[\r\n\x00]/', $value) === 1) {
				throw new UfmTransportError('refused', 'invalid request header');
			}

			$raw .= $name . ': ' . $value . "\r\n";
		}

		$raw .= "\r\n";

		$connectDeadline = min($deadline, microtime(true) + $this->connectTimeout);

		if ($connectDeadline <= microtime(true)) {
			throw new UfmTransportError('timeout', 'deadline exceeded before connect');
		}

		$caSnapshot = $caPem !== null ? self::writeCaSnapshot($caPem) : null;

		try {
			$ssl = [
				'verify_peer'         => true,
				'verify_peer_name'    => true,
				'allow_self_signed'   => false,
				'peer_name'           => $endpoint->host,
				'SNI_enabled'         => true,
				'disable_compression' => true,
			];

			if ($caSnapshot !== null) {
				$ssl['cafile'] = $caSnapshot['file'];
			}

			if ($normalizedPin !== null) {
				$ssl['capture_peer_cert'] = true;
			}

			$ctx = stream_context_create(['ssl' => $ssl]);
			$fp  = $this->connect($endpoint, $connectDeadline, $ctx);

			try {
				if ($endpoint->scheme === 'https' && $normalizedPin !== null) {
					$params  = stream_context_get_params($fp);
					$sslOpts = is_array($params['options']['ssl'] ?? null) ? $params['options']['ssl'] : [];
					$cert    = $sslOpts['peer_certificate'] ?? null;

					if (!$cert instanceof \OpenSSLCertificate || !self::verifySpkiPin($cert, $normalizedPin)) {
						throw new UfmTransportError('tls_pin', 'server certificate SPKI pin mismatch');
					}
				}

				for ($off = 0; $off < strlen($raw); $off += $n) {
					$this->limit($fp, $deadline);
					$n = @fwrite($fp, substr($raw, $off, 65536));

					if (stream_get_meta_data($fp)['timed_out']) {
						throw new UfmTransportError('timeout', 'request write timed out');
					}

					if ($n === false || $n === 0) {
						throw new UfmTransportError('unreachable', 'request write failed');
					}
				}

				$buffer    = '';
				$headBytes = 0;

				while (true) {
					$headEnd = strpos($buffer, "\r\n\r\n");

					while ($headEnd === false) {
						if ($headBytes + strlen($buffer) > self::MAX_HEADER_BYTES) {
							throw new UfmTransportError('too_large', 'response headers too large');
						}

						if (feof($fp)) {
							throw new UfmTransportError('malformed', 'connection closed in headers');
						}

						$buffer .= $this->readSome($fp, $deadline);
						$headEnd = strpos($buffer, "\r\n\r\n");
					}

					$headBytes += $headEnd + 4;

					if ($headBytes > self::MAX_HEADER_BYTES) {
						throw new UfmTransportError('too_large', 'response headers too large');
					}

					[$status, $respHeaders] = self::parseHead(substr($buffer, 0, $headEnd));
					$rest                   = substr($buffer, $headEnd + 4);

					if ($status === 101) {
						throw new UfmTransportError('malformed', 'unexpected 101 response');
					}

					if ($status >= 200) {
						break;
					}

					$buffer = $rest;
				}

				if ($status === 204 || $status === 304) {
					return new UfmHttpResponse($status, $respHeaders, '');
				}

				if ($status >= 300 && $status < 400) {
					throw new UfmTransportError('refused', 'redirect refused');
				}

				$chunked = str_contains(strtolower($respHeaders['transfer-encoding'] ?? ''), 'chunked');
				$length  = null;

				if (!$chunked && isset($respHeaders['content-length'])) {
					if (preg_match('/^\d{1,12}$/', $respHeaders['content-length']) !== 1) {
						throw new UfmTransportError('malformed', 'invalid content-length');
					}

					$length = (int) $respHeaders['content-length'];

					if ($length > $this->maxBytes) {
						throw new UfmTransportError('too_large', 'response exceeds size cap');
					}
				}

				while (!feof($fp) && ($length === null || strlen($rest) < $length)) {
					$rest .= $this->readSome($fp, $deadline);

					if (strlen($rest) > $this->maxBytes + ($chunked ? 65536 : 0)) {
						throw new UfmTransportError('too_large', 'response exceeds size cap');
					}
				}

				if ($length !== null && strlen($rest) < $length) {
					throw new UfmTransportError('malformed', 'truncated response body');
				}

				$body = $chunked ? self::dechunk($rest) : ($length === null ? $rest : substr($rest, 0, $length));

				if (strlen($body) > $this->maxBytes) {
					throw new UfmTransportError('too_large', 'response exceeds size cap');
				}

				return new UfmHttpResponse($status, $respHeaders, $body);
			} finally {
				fclose($fp);
			}
		} finally {
			if ($caSnapshot !== null) {
				@unlink($caSnapshot['file']);
				@rmdir($caSnapshot['dir']);
			}
		}
	}

	/**
	 * Accepts "sha256/<base64>" or 64-character hex SHA-256 of SubjectPublicKeyInfo DER.
	 * Returns raw 32-byte digest or null if invalid.
	 */
	public static function normalizeSpkiPin(string $pin): ?string {
		$pin = trim($pin);

		if (str_starts_with($pin, 'sha256/')) {
			$decoded = base64_decode(substr($pin, 7), true);

			return is_string($decoded) && strlen($decoded) === 32 ? $decoded : null;
		}

		if (strlen($pin) === 64 && ctype_xdigit($pin)) {
			$bin = hex2bin($pin);

			return is_string($bin) && strlen($bin) === 32 ? $bin : null;
		}

		return null;
	}

	/**
	 * Compute the raw SHA-256 digest of a certificate's SubjectPublicKeyInfo DER.
	 */
	public static function verifySpkiPin(\OpenSSLCertificate $cert, string $expectedDigest): bool {
		$pubKey = openssl_pkey_get_public($cert);

		if ($pubKey === false) {
			return false;
		}

		$details = openssl_pkey_get_details($pubKey);

		if (!is_array($details) || !isset($details['key']) || !is_string($details['key'])) {
			return false;
		}

		$pem = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $details['key']);

		if (!is_string($pem) || $pem === '') {
			return false;
		}

		$der = base64_decode($pem, true);

		if (!is_string($der) || $der === '') {
			return false;
		}

		return hash_equals($expectedDigest, hash('sha256', $der, true));
	}

	/**
	 * Write validated CA bundle bytes to a private, mode-0700 temporary snapshot
	 * so TLS consumes the exact bytes validated by SecureFile::read() rather than
	 * reopening the original pathname.
	 *
	 * @param string $pem
	 * @return array{dir: string, file: string}
	 * @throws UfmTransportError
	 */
	private static function writeCaSnapshot(string $pem): array {
		$base = rtrim(sys_get_temp_dir(), '/');
		$dir  = '';

		for ($attempt = 0; $attempt < 5; $attempt++) {
			$candidate = $base . '/fabric-ca-' . bin2hex(random_bytes(16));

			if (@mkdir($candidate, 0700)) {
				$dir = $candidate;

				break;
			}
		}

		if ($dir === '') {
			throw new UfmTransportError('config', 'unable to create private CA snapshot directory');
		}

		$file   = $dir . '/ca.pem';
		$handle = @fopen($file, 'xb');

		if ($handle === false) {
			@rmdir($dir);

			throw new UfmTransportError('config', 'unable to create private CA snapshot file');
		}

		try {
			@chmod($file, 0600);
			$written = fwrite($handle, $pem);
			$closed  = fclose($handle);
			$handle  = null;

			if ($written !== strlen($pem) || !$closed) {
				@unlink($file);
				@rmdir($dir);

				throw new UfmTransportError('config', 'unable to write private CA snapshot file');
			}
		} catch (\Throwable $e) {
			if (is_resource($handle)) {
				fclose($handle);
			}

			@unlink($file);
			@rmdir($dir);

			throw $e;
		}

		return ['dir' => $dir, 'file' => $file];
	}

	/**
	 * Resolve the endpoint host, connect TCP, and perform the TLS handshake
	 * using one shared remaining deadline across all stages.
	 *
	 * @param UfmEndpoint $endpoint
	 * @param float $connectDeadline
	 * @param resource $ctx
	 * @return resource
	 * @throws UfmTransportError
	 */
	private function connect(UfmEndpoint $endpoint, float $connectDeadline, $ctx) {
		$addresses = $this->resolveAddresses($endpoint->host, $connectDeadline);
		$lastError = null;

		foreach ($addresses as $address) {
			if ($connectDeadline - microtime(true) <= 0.0) {
				throw new UfmTransportError('timeout', 'connect timed out');
			}

			try {
				$fp = $this->connectTcp($address, $endpoint->port, $connectDeadline, $ctx);
			} catch (UfmTransportError $e) {
				$lastError = $e;

				if ($e->kind === 'timeout') {
					throw $e;
				}

				continue;
			}

			try {
				if ($endpoint->scheme === 'https') {
					$this->enableTls($fp, $connectDeadline);
				}

				stream_set_blocking($fp, true);

				return $fp;
			} catch (\Throwable $e) {
				fclose($fp);

				throw $e;
			}
		}

		throw $lastError ?? new UfmTransportError('unreachable', 'connect failed');
	}

	/**
	 * Resolve a host into IP literals while respecting the shared connection
	 * deadline before and after lookup.
	 *
	 * @param string $host
	 * @param float $connectDeadline
	 * @return list<string>
	 * @throws UfmTransportError
	 */
	private function resolveAddresses(string $host, float $connectDeadline): array {
		if ($connectDeadline - microtime(true) <= 0.0) {
			throw new UfmTransportError('timeout', 'connect timed out');
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			return [$host];
		}

		$addresses = [];
		$ipv4      = gethostbynamel($host);

		if (is_array($ipv4)) {
			foreach ($ipv4 as $ip) {
				if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
					$addresses[] = $ip;
				}
			}
		}

		if ($connectDeadline - microtime(true) <= 0.0) {
			throw new UfmTransportError('timeout', 'connect timed out');
		}

		if ($addresses === [] && function_exists('dns_get_record')) {
			$records = @dns_get_record($host, DNS_AAAA);

			if (is_array($records)) {
				foreach ($records as $record) {
					$ipv6 = is_string($record['ipv6'] ?? null) ? $record['ipv6'] : '';

					if ($ipv6 !== '' && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
						$addresses[] = $ipv6;
					}
				}
			}
		}

		if ($connectDeadline - microtime(true) <= 0.0) {
			throw new UfmTransportError('timeout', 'connect timed out');
		}

		if ($addresses === [] && strtolower($host) === 'localhost') {
			return ['127.0.0.1', '::1'];
		}

		if ($addresses === []) {
			throw new UfmTransportError('unreachable', 'connect failed');
		}

		return array_values(array_unique($addresses));
	}

	/**
	 * Open a non-blocking TCP connection and wait for completion within the
	 * remaining connection deadline.
	 *
	 * @param string $ip
	 * @param int $port
	 * @param float $connectDeadline
	 * @param resource $ctx
	 * @return resource
	 * @throws UfmTransportError
	 */
	private function connectTcp(string $ip, int $port, float $connectDeadline, $ctx) {
		$left = $connectDeadline - microtime(true);

		if ($left <= 0.0) {
			throw new UfmTransportError('timeout', 'connect timed out');
		}

		$formatted = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
		$address   = 'tcp://' . $formatted . ':' . $port;
		$warnings  = [];

		set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
			$warnings[] = $message;

			return true;
		});

		try {
			$fp = stream_socket_client($address, $errno, $errstr, $left, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $ctx);
		} finally {
			restore_error_handler();
		}

		if ($fp === false) {
			$detail = implode(' | ', array_merge($warnings, ["$errno $errstr"]));

			throw new UfmTransportError(str_contains($detail, 'timed out') ? 'timeout' : 'unreachable', self::classify($detail));
		}

		stream_set_blocking($fp, false);

		$left = $connectDeadline - microtime(true);

		if ($left <= 0.0) {
			fclose($fp);

			throw new UfmTransportError('timeout', 'connect timed out');
		}

		$read   = null;
		$write  = [$fp];
		$except = [$fp];
		$sec    = (int) floor($left);
		$usec   = max(0, (int) (($left - $sec) * 1000000));
		$ready  = @stream_select($read, $write, $except, $sec, $usec);

		if ($ready === 0) {
			fclose($fp);

			throw new UfmTransportError('timeout', 'connect timed out');
		}

		if ($ready === false) {
			fclose($fp);

			throw new UfmTransportError('unreachable', 'connect failed');
		}

		if (@stream_socket_get_name($fp, true) === false) {
			fclose($fp);

			throw new UfmTransportError('unreachable', 'connection refused');
		}

		return $fp;
	}

	/**
	 * Complete a non-blocking TLS 1.2/1.3 handshake bounded by the remaining
	 * connection deadline.
	 *
	 * @param resource $fp
	 * @param float $connectDeadline
	 * @return void
	 * @throws UfmTransportError
	 */
	private function enableTls($fp, float $connectDeadline): void {
		$cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

		while (true) {
			$left = $connectDeadline - microtime(true);

			if ($left <= 0.0) {
				throw new UfmTransportError('timeout', 'connect timed out');
			}

			$warnings = [];
			set_error_handler(static function (int $no, string $message) use (&$warnings): bool {
				$warnings[] = $message;

				return true;
			});

			try {
				$enabled = stream_socket_enable_crypto($fp, true, $cryptoMethod);
			} finally {
				restore_error_handler();
			}

			if ($enabled === true) {
				return;
			}

			if ($enabled === false) {
				$detail = implode(' | ', $warnings);

				throw new UfmTransportError(str_contains($detail, 'timed out') ? 'timeout' : 'unreachable', self::classify($detail));
			}

			$left = $connectDeadline - microtime(true);

			if ($left <= 0.0) {
				throw new UfmTransportError('timeout', 'connect timed out');
			}

			$wait   = min($left, 0.25);
			$read   = [$fp];
			$write  = null;
			$except = [$fp];
			$sec    = (int) floor($wait);
			$usec   = max(0, (int) (($wait - $sec) * 1000000));
			$ready  = @stream_select($read, $write, $except, $sec, $usec);

			if ($ready === false) {
				throw new UfmTransportError('unreachable', 'connect failed');
			}
		}
	}

	/**
	 * @param resource $fp
	 */
	private function limit($fp, float $deadline): void {
		$left = $deadline - microtime(true);

		if ($left <= 0) {
			throw new UfmTransportError('timeout', 'deadline exceeded');
		}

		stream_set_timeout($fp, (int) $left, (int) (fmod($left, 1) * 1e6));
	}

	/**
	 * @param resource $fp
	 */
	private function readSome($fp, float $deadline): string {
		$this->limit($fp, $deadline);
		$chunk = @fread($fp, 8192);

		if (stream_get_meta_data($fp)['timed_out']) {
			throw new UfmTransportError('timeout', 'socket read timed out');
		}

		return $chunk === false ? '' : $chunk;
	}

	/**
	 * @return array{0: int, 1: array<string, string>}
	 */
	private static function parseHead(string $head): array {
		$lines = explode("\r\n", $head);

		if (preg_match('#^HTTP/1\.[01] (\d{3})(?: |$)#', (string) array_shift($lines), $m) !== 1) {
			throw new UfmTransportError('malformed', 'invalid HTTP status line');
		}

		$headers = [];

		foreach ($lines as $line) {
			$pos = strpos($line, ':');

			if ($pos === false || $pos === 0 || $line[0] === ' ' || $line[0] === "\t") {
				throw new UfmTransportError('malformed', 'invalid HTTP header line');
			}

			$name  = strtolower(substr($line, 0, $pos));
			$value = trim(substr($line, $pos + 1), " \t");

			if ($name === 'content-length' && isset($headers[$name]) && $headers[$name] !== $value) {
				throw new UfmTransportError('malformed', 'conflicting content-length');
			}

			$headers[$name] = $value;
		}

		return [(int) $m[1], $headers];
	}

	/**
	 * Dechunk.
	 *
	 * @param string $raw
	 * @return string
	 * @throws UfmTransportError
	 */
	private static function dechunk(string $raw): string {
		$out = '';
		$pos = 0;

		while (true) {
			$eol = strpos($raw, "\r\n", $pos);

			if ($eol === false || preg_match('/^([0-9A-Fa-f]{1,8})(?:;[^\r\n]*)?$/', substr($raw, $pos, $eol - $pos), $m) !== 1) {
				throw new UfmTransportError('malformed', 'invalid chunk size');
			}

			$size = (int) hexdec($m[1]);
			$pos  = $eol + 2;

			if ($size === 0) {
				while (true) {
					$eol = strpos($raw, "\r\n", $pos);

					if ($eol === false) {
						throw new UfmTransportError('malformed', 'missing chunked terminator');
					}

					$line = substr($raw, $pos, $eol - $pos);
					$pos  = $eol + 2;

					if ($line === '') {
						return $out;
					}

					if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+:/', $line) !== 1) {
						throw new UfmTransportError('malformed', 'invalid chunked trailer');
					}
				}
			}

			if (strlen($raw) < $pos + $size + 2 || substr($raw, $pos + $size, 2) !== "\r\n") {
				throw new UfmTransportError('malformed', 'invalid chunk data');
			}

			$out .= substr($raw, $pos, $size);
			$pos += $size + 2;
		}
	}

	/**
	 * Classify.
	 *
	 * @param string $message
	 * @return string
	 */
	private static function classify(string $message): string {
		return match (true) {
			str_contains($message, 'certificate verify failed') => 'tls certificate not trusted',
			str_contains($message, 'did not match expected')    => 'tls name mismatch',
			str_contains($message, 'timed out')                 => 'connect timed out',
			str_contains($message, 'refused')                   => 'connection refused',
			default                                             => 'connect failed',
		};
	}
}
