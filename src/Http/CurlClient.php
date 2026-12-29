<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Http;

use AIAccess\{CommunicationException, Helpers, RequestNotSentException};
use function defined, is_array, is_string, strlen;


/**
 * cURL-based implementation of the HTTP Client interface.
 */
final class CurlClient implements Client
{
	private string $userAgent = 'ai-access-php';

	/** Default timeouts in seconds */
	private int $connectTimeout = 10;
	private int $requestTimeout = 180;
	private ?string $proxy = null;

	/** kept between requests so the TLS connection survives a tool loop */
	private ?\CurlHandle $handle = null;


	public function setOptions(
		?int $connectTimeout = null,
		?int $requestTimeout = null,
		?string $proxy = null,
	): static
	{
		if ($connectTimeout !== null) {
			$this->connectTimeout = $connectTimeout;
		}
		if ($requestTimeout !== null) {
			$this->requestTimeout = $requestTimeout;
		}
		if ($proxy !== null) {
			$this->proxy = $proxy;
		}
		return $this;
	}


	public function fetch(
		string $url,
		string|array|FormData|null $payload = null,
		array $headers = [],
		?string $method = null,
		?\Closure $onChunk = null,
	): Response
	{
		$ch = $this->create($payload, $headers, $url, $method);
		try {
			return $onChunk === null
				? $this->execute($ch)
				: $this->executeStream($ch, $onChunk);
		} finally {
			$this->handle = $ch;
		}
	}


	/** @param \Closure(string): (bool|null) $onChunk */
	private function executeStream(\CurlHandle $ch, \Closure $onChunk): Response
	{
		$rawHeaders = $errorBody = '';
		$stopped = false;

		// a long answer legitimately streams for minutes, so the question is not how long
		// the whole thing takes but whether it has stalled
		curl_setopt($ch, CURLOPT_TIMEOUT, 0);
		curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
		curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, max($this->connectTimeout, $this->requestTimeout));

		curl_setopt($ch, CURLOPT_HEADER, false);
		curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, string $line) use (&$rawHeaders): int {
			$rawHeaders .= $line;
			return strlen($line);
		});
		curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, string $chunk) use ($onChunk, &$errorBody, &$stopped): int {
			// anything but success is not a stream: an error is a JSON body the caller needs
			// whole, and a redirect body (redirects are not followed) is no answer at all
			if (curl_getinfo($ch, CURLINFO_RESPONSE_CODE) >= 300) {
				$errorBody .= $chunk;
				return strlen($chunk);
			}

			$returned = false;
			try {
				$stopped = $onChunk($chunk) === false;
				$returned = true;
			} finally {
				if (!$returned) {
					// an exception, or the end of the Fiber that waited for the next chunk; before PHP 8.6
					// cURL would read the rest of the answer first, so the transfer is left to time out
					curl_setopt($ch, CURLOPT_TIMEOUT_MS, 1);
				}
			}
			return $stopped ? 0 : strlen($chunk); // 0 aborts the transfer
		});

		if (curl_exec($ch) === false && !$stopped) {
			throw $this->createException($ch);
		}

		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($errorBody !== '') {
			// a streaming endpoint keeps announcing text/event-stream even when it answers with
			// a JSON error, so the content type says nothing here and the body is tried as JSON
			$decoded = json_decode($errorBody, associative: true);
			$errorBody = is_array($decoded) ? $decoded : $errorBody;
		}

		return new Response($httpCode, $this->parseHeaders($rawHeaders), $errorBody === '' ? null : $errorBody);
	}


	/**
	 * @param string|mixed[]|FormData|null $payload
	 * @param string[] $headers
	 * @param non-empty-string|null $method
	 */
	private function create(
		array|string|FormData|null $payload,
		array $headers,
		string $url,
		?string $method,
	): \CurlHandle
	{
		// the handle is taken and the property cleared, so two transfers can never share
		// one handle - even when a fiber suspends a stream mid-flight and other code
		// fires a request meanwhile, that request simply builds a fresh handle
		if ($this->handle !== null) {
			$ch = $this->handle;
			$this->handle = null;
			curl_reset($ch);
		} else {
			$ch = curl_init();
		}
		assert($url !== '');
		curl_setopt($ch, CURLOPT_URL, $url);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method ?? ($payload === null ? 'GET' : 'POST'));
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connectTimeout);
		curl_setopt($ch, CURLOPT_TIMEOUT, max($this->connectTimeout, $this->requestTimeout));
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
		curl_setopt($ch, CURLOPT_ENCODING, '');
		if (defined('CURLOPT_PROTOCOLS_STR')) {
			curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
		}

		// header names are case-insensitive on the wire, so the defaults below must not
		// duplicate a header the caller spelled differently
		$headers = array_change_key_case($headers);

		if ($payload instanceof FormData) {
			$tmp = [];
			foreach ($payload->getItems() as $field => $info) {
				if (isset($info['value'])) {
					$tmp[$field] = $info['value'];
				} elseif (isset($info['content'])) {
					$tmp[$field] = new \CURLStringFile($info['content'], $info['name'], $info['mime'] ?? 'application/octet-stream');
				} else {
					$tmp[$field] = new \CURLFile($info['path'], $info['mime'] ?? 'application/octet-stream', $info['name']);
				}
			}
			curl_setopt($ch, CURLOPT_POSTFIELDS, $tmp);

		} elseif (is_array($payload)) {
			$headers['content-type'] = 'application/json';
			$headers['accept'] = 'application/json';
			// an empty array would go out as a list, which Gemini rejects
			curl_setopt($ch, CURLOPT_POSTFIELDS, Helpers::encodeJson($payload ?: new \stdClass));

		} elseif (is_string($payload)) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
		}

		$headers += ['user-agent' => $this->userAgent];
		$tmp = array_map(fn($k, $v) => "$k: $v", array_keys($headers), array_values($headers));
		curl_setopt($ch, CURLOPT_HTTPHEADER, $tmp);

		$proxy = $this->proxy;
		if ($proxy !== null && $proxy !== '') {
			curl_setopt($ch, CURLOPT_PROXY, $proxy);
		}

		return $ch;
	}


	private function execute(\CurlHandle $ch): Response
	{
		$response = curl_exec($ch);
		if ($response === false) {
			throw $this->createException($ch);
		}

		assert(is_string($response));
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		$headers = substr($response, 0, $headerSize);
		$data = substr($response, $headerSize);
		$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: '';
		if ($data !== '' && $httpCode >= 400) {
			// the status says enough, so a broken body must not hide it; and some APIs send
			// a JSON error under text/plain, so the body is tried as JSON whatever its type
			$decoded = json_decode($data, associative: true);
			$data = is_array($decoded) ? $decoded : $data;
		} elseif ($data !== '' && preg_match('~^application/json|\+json~', $contentType)) {
			$data = Helpers::decodeJson($data);
		}

		return new Response($httpCode, $this->parseHeaders($headers), $data);
	}


	private function createException(\CurlHandle $ch): CommunicationException
	{
		$errorNo = curl_errno($ch);
		$message = 'cURL request failed: [' . $errorNo . '] ' . curl_error($ch);
		// curl counts only what it has really written, so a failed connection leaves zero here
		return curl_getinfo($ch, CURLINFO_REQUEST_SIZE) === 0
			? new RequestNotSentException($message, $errorNo)
			: new CommunicationException($message, $errorNo);
	}


	/**
	 * Parses raw HTTP headers into an associative array.
	 * Normalizes header names to lowercase.
	 * @return array<string, string[]>
	 */
	private function parseHeaders(string $rawHeaders): array
	{
		$headers = [];
		$lines = explode("\r\n", trim($rawHeaders));
		array_shift($lines); // Skip the first line (HTTP status line)

		foreach ($lines as $line) {
			if (!str_contains($line, ':')) {
				continue;
			}

			[$name, $value] = explode(':', $line, 2);
			$name = strtolower(trim($name));
			$headers[$name][] = trim($value);
		}

		return $headers;
	}
}
