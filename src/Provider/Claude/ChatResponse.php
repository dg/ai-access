<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\Claude;

use AIAccess\{Chat, Helpers};
use AIAccess\Chat\FinishReason;
use Nette\Schema\Elements\Structure;
use function is_array, is_string;


/**
 * Represents a response from the Claude API.
 */
final class ChatResponse implements Chat\Response
{
	public const Provider = 'claude';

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

		return match ($this->getRawFinishReason()) {
			'end_turn', 'stop_sequence' => FinishReason::Complete,
			'max_tokens', 'model_context_window_exceeded' => FinishReason::TokenLimit,
			'tool_use' => FinishReason::ToolCall,
			'refusal' => FinishReason::ContentFiltered,
			default => FinishReason::Unknown,
		};
	}


	public function getRawFinishReason(): mixed
	{
		return $this->rawResponse['stop_reason'] ?? null;
	}


	public function getUsage(): ?Chat\Usage
	{
		$usage = $this->rawResponse['usage'] ?? null;
		if (!is_array($usage)) {
			return null;
		}

		$input = Helpers::intOrNull($usage['input_tokens'] ?? null);
		$output = Helpers::intOrNull($usage['output_tokens'] ?? null);
		$cacheRead = Helpers::intOrNull($usage['cache_read_input_tokens'] ?? null);
		$cacheWrite = Helpers::intOrNull($usage['cache_creation_input_tokens'] ?? null);
		return new Chat\Usage(
			inputTokens: $input,
			outputTokens: $output,
			reasoningTokens: Helpers::intOrNull($usage['output_tokens_details']['thinking_tokens'] ?? null),
			cacheReadTokens: $cacheRead,
			cacheWriteTokens: $cacheWrite,
			raw: $usage,
			// no total is reported, and the input is without the cache
			totalTokens: Helpers::sumOrNull($input, $output, $cacheRead, $cacheWrite),
		);
	}


	/**
	 * Summarized chain of thought, if the model produced one. Not part of getText().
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
		if (!is_array($data['content'] ?? null)) {
			return;
		}

		$textParts = $thinkingParts = [];
		foreach ($data['content'] as $block) {
			$type = $block['type'] ?? null;
			if ($type === 'text' && is_string($block['text'] ?? null)) {
				$textParts[] = $block['text'];
				$this->parts[] = new Chat\TextPart($block['text'], self::Provider, $block);
			} elseif ($type === 'thinking' && is_string($block['thinking'] ?? null)) {
				$thinkingParts[] = $block['thinking'];
				// signature must come back unchanged, and display:omitted leaves the text empty
				$this->parts[] = new Chat\ReasoningPart($block['thinking'] === '' ? null : $block['thinking'], self::Provider, $block);
			} elseif ($type === 'redacted_thinking') {
				$this->parts[] = new Chat\ReasoningPart(null, self::Provider, $block);
			} elseif ($type === 'tool_use' && isset($block['id'], $block['name'])) {
				[$arguments, $error] = Helpers::decodeArguments($block['input'] ?? null);
				$this->parts[] = new Chat\ToolCallPart(
					(string) $block['id'],
					(string) $block['name'],
					$arguments,
					$error,
					self::Provider,
					[...$block, 'input' => $arguments], // the API takes nothing but an object back
				);
			}
		}

		$this->text = ($text = implode("\n", $textParts)) === '' ? null : $text;
		$this->reasoning = ($thinking = implode("\n", $thinkingParts)) === '' ? null : $thinking;
	}
}
