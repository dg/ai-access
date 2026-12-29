<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\Gemini;

use AIAccess\{Chat, Helpers, Media};
use AIAccess\Chat\FinishReason;
use Nette\Schema\Elements\Structure;
use function is_array, is_string;


/**
 * Represents a response from the Gemini API.
 */
final class ChatResponse implements Chat\Response
{
	public const Provider = 'gemini';

	private ?string $text = null;
	private ?string $reasoning = null;

	/** @var list<Chat\Part> */
	private array $parts = [];


	public function __construct(
		/** @var mixed[] */
		private readonly array $rawResponse,
		/** the caller stopped a stream, so the answer is whatever had arrived */
		private readonly bool $cancelled = false,
		/**
		 * the schema the answer was asked for; a Nette schema validates and casts it in getJson()
		 * @var mixed[]|Structure|null
		 */
		private readonly array|Structure|null $schema = null,
	) {
		$this->parseRawResponse($this->rawResponse);
	}


	public function getText(): string
	{
		return $this->text ?? '';
	}


	public function getFinishReason(): FinishReason
	{
		if ($this->cancelled) {
			return FinishReason::Cancelled;
		}

		// a function call is announced in the parts, never in finishReason, which stays STOP;
		// any other reason means the model did not finish and matters more than the call
		if ($this->getToolCalls() && $this->getRawFinishReason() === 'STOP') {
			return FinishReason::ToolCall;
		}

		// a blocked prompt has no candidates at all; the reason lives in promptFeedback
		if (isset($this->rawResponse['promptFeedback']['blockReason'])) {
			return FinishReason::ContentFiltered;
		}

		return match ($this->getRawFinishReason()) {
			'STOP' => FinishReason::Complete,
			'MAX_TOKENS' => FinishReason::TokenLimit,
			'SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII',
			'IMAGE_SAFETY', 'IMAGE_PROHIBITED_CONTENT', 'IMAGE_RECITATION' => FinishReason::ContentFiltered,
			default => FinishReason::Unknown,
		};
	}


	public function getRawFinishReason(): mixed
	{
		return $this->rawResponse['candidates'][0]['finishReason']
			?? $this->rawResponse['promptFeedback']['blockReason']
			?? null;
	}


	/**
	 * Summary of the model's thinking, if it was requested. Not part of getText().
	 */
	public function getReasoning(): ?string
	{
		return $this->reasoning;
	}


	public function getMessage(): Chat\Message
	{
		return new Chat\Message($this->parts, Chat\Role::Model);
	}


	/** @return list<Chat\ToolCallPart> */
	public function getToolCalls(): array
	{
		return array_values(array_filter($this->parts, fn($part) => $part instanceof Chat\ToolCallPart));
	}


	public function getUsage(): ?Chat\Usage
	{
		$usage = $this->rawResponse['usageMetadata'] ?? null;
		return is_array($usage)
			? new Chat\Usage(
				inputTokens: Helpers::intOrNull($usage['promptTokenCount'] ?? null),
				outputTokens: Helpers::intOrNull($usage['candidatesTokenCount'] ?? null),
				reasoningTokens: Helpers::intOrNull($usage['thoughtsTokenCount'] ?? null),
				cacheReadTokens: Helpers::intOrNull($usage['cachedContentTokenCount'] ?? null),
				raw: $usage,
				totalTokens: Helpers::intOrNull($usage['totalTokenCount'] ?? null),
			)
			: null;
	}


	public function getJson(): mixed
	{
		return Helpers::decodeResponseJson($this->getText(), $this->schema);
	}


	public function getRawResponse(): array
	{
		return $this->rawResponse;
	}


	/** @param mixed[] $data */
	private function parseRawResponse(array $data): void
	{
		if (isset($data['promptFeedback']['blockReason'])) {
			return;
		}

		$textParts = $thoughtParts = [];
		if (is_array($data['candidates'][0]['content']['parts'] ?? null)) {
			foreach ($data['candidates'][0]['content']['parts'] as $index => $part) {
				if (is_array($part['functionCall'] ?? null)) {
					// Gemini often omits the id and pairs the result by name instead
					$call = $part['functionCall'];
					$this->parts[] = new Chat\ToolCallPart(
						(string) ($call['id'] ?? ($call['name'] ?? '') . '#' . $index),
						(string) ($call['name'] ?? ''),
						is_array($call['args'] ?? null) ? $call['args'] : [],
						provider: self::Provider,
						raw: $part,
					);
					continue;
				} elseif (is_array($part['inlineData'] ?? null) && ($part['thought'] ?? false)) {
					// a draft drawn while thinking is not the answer, but it belongs back into the history
					$this->parts[] = new Chat\ReasoningPart(null, self::Provider, $part);
					continue;
				} elseif (is_array($part['inlineData'] ?? null)) {
					// bytes that do not decode are skipped like any other unreadable part, so a chat
					// keeps its text; the image path reports it instead, see ImageRequest::generate()
					$encoded = $part['inlineData']['data'] ?? null;
					$decoded = is_string($encoded) ? base64_decode($encoded, strict: true) : false;
					if ($decoded !== false) {
						$mime = $part['inlineData']['mimeType'] ?? null;
						$this->parts[] = new Media(
							$decoded,
							is_string($mime) ? $mime : 'image/png',
							$data,
							provider: self::Provider,
							extra: array_diff_key($part, ['inlineData' => 1]), // not the data again, a history may be stored
						);
					}
					continue;
				} elseif (!is_string($part['text'] ?? null)) {
					continue;
				} elseif ($part['thought'] ?? false) {
					$thoughtParts[] = $part['text'];
					$this->parts[] = new Chat\ReasoningPart($part['text'], self::Provider, $part);
				} else {
					// a part may be empty and exist only to carry a thoughtSignature; it has to
					// survive into the parts for the round trip
					if ($part['text'] !== '') {
						$textParts[] = $part['text'];
					}
					$this->parts[] = new Chat\TextPart($part['text'], self::Provider, $part);
				}
			}
		}

		// joined with nothing: Gemini text parts are slices of one continuous answer
		// (a signature carrier, say), not separate blocks
		$this->text = ($text = implode('', $textParts)) === '' ? null : $text;
		$this->reasoning = ($thoughts = implode("\n", $thoughtParts)) === '' ? null : $thoughts;
	}
}
