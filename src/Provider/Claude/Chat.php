<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\Claude;

use AIAccess;
use AIAccess\Chat\{Effort, Role};
use AIAccess\ServiceException;
use Nette\Schema\Elements\Structure;
use function is_array;


/**
 * Claude implementation of a chat session state container.
 */
final class Chat extends AIAccess\Chat\Chat
{
	/** @var mixed[] */
	private array $options = [];

	/** @var mixed[]|Structure|null */
	private array|Structure|null $responseSchema = null;

	private bool $cacheSystemInstruction = false;


	public function __construct(
		private readonly Client $client,
		string $model,
	) {
		$this->setModel($model);
	}


	/**
	 * Sets options specific to this Claude chat session.
	 * @param  ?int  $maxOutputTokens  Maximum tokens to generate (max_tokens)
	 * @param  string|string[]|null  $stopSequences  Sequences where the API will stop generating
	 * @param  ?float  $temperature  Controls randomness (0.0-1.0). Works on 4.6 and older only.
	 * @param  ?int  $topK  Top-k sampling parameter. Same restriction as temperature.
	 * @param  ?float  $topP  Nucleus sampling parameter. Same restriction as temperature.
	 * @param  ?bool  $cacheSystemInstruction  Caches the prompt up to the system instruction, worth it when many requests share it.
	 */
	public function setOptions(
		?int $maxOutputTokens = null,
		string|array|null $stopSequences = null,
		?float $temperature = null,
		?int $topK = null,
		?float $topP = null,
		?bool $cacheSystemInstruction = null,
	): static
	{
		$this->cacheSystemInstruction = $cacheSystemInstruction ?? $this->cacheSystemInstruction;
		$this->options = [...$this->options, ...array_filter(
			[
				'max_tokens' => $maxOutputTokens,
				'stop_sequences' => $stopSequences === null ? null : (array) $stopSequences,
				'temperature' => $temperature,
				'top_k' => $topK,
				'top_p' => $topP,
			],
			fn($value) => $value !== null,
		)];
		return $this;
	}


	/**
	 * Counts tokens for the current chat history, system instruction, tools and thinking mode.
	 * @throws ServiceException
	 */
	public function countTokens(): int
	{
		$payload = $this->buildPayload();
		$payload = array_intersect_key($payload, array_flip(['model', 'messages', 'system', 'tools', 'tool_choice', 'thinking']));
		$response = $this->client->callApi('v1/messages/count_tokens', $payload);
		return AIAccess\Helpers::expectInt($response['input_tokens'] ?? null, 'input_tokens');
	}


	/**
	 * Constrains the answer to the given JSON Schema. Read the result with Response::getJson().
	 * @param  mixed[]|Structure  $schema  JSON Schema, or a Nette schema that also validates and casts the answer
	 */
	public function setResponseSchema(array|Structure $schema): static
	{
		if ($schema instanceof Structure) {
			self::fitSchema(AIAccess\Helpers::exportSchema($schema));
		}
		$this->responseSchema = $schema;
		return $this;
	}


	protected function generateResponse(): ChatResponse
	{
		return new ChatResponse($this->client->callApi('v1/messages', $this->buildPayload()), schema: $this->responseSchema);
	}


	protected function generateStreamResponse(\Closure $onDelta): ChatResponse
	{
		$accumulator = new StreamAccumulator;
		$stopped = AIAccess\Http\SseStream::consume(
			fn(\Closure $onChunk) => $this->client->callApiStream('v1/messages', $this->buildPayload(), $onChunk),
			fn(?string $name, string $json) => $accumulator->event($name, $json, $onDelta),
		);
		return new ChatResponse($accumulator->getResponse(), cancelled: $stopped, schema: $this->responseSchema);
	}


	/**
	 * Builds the payload for the Claude API messages request.
	 * @return mixed[]
	 * @internal
	 */
	public function buildPayload(): array
	{
		if (!$this->messages) {
			throw new AIAccess\LogicException('Cannot send request with empty message history.');
		}

		$messages = [];
		foreach ($this->messages as $message) {
			// a turn left with nothing to send (only another provider's payload, say)
			// must be dropped, because the API rejects empty content
			if (($content = $this->buildContent($message)) === '' || $content === []) {
				continue;
			}
			$messages[] = [
				'role' => match ($message->getRole()) {
					Role::User, Role::Tool => 'user',
					Role::Model => 'assistant',
				},
				'content' => $content,
			];
		}

		$payload = [
			'model' => $this->model,
			'messages' => $messages,
			'max_tokens' => $this->options['max_tokens'] ?? 4096,
		] + $this->options;

		if ($this->systemInstruction !== null) {
			$payload['system'] = $this->cacheSystemInstruction
				? [['type' => 'text', 'text' => $this->systemInstruction, 'cache_control' => ['type' => 'ephemeral']]]
				: $this->systemInstruction;
		}

		if ($this->responseSchema !== null) {
			$payload['output_config']['format'] = [
				'type' => 'json_schema',
				'schema' => $this->responseSchema instanceof Structure
					? self::fitSchema(AIAccess\Helpers::exportSchema($this->responseSchema))
					: $this->responseSchema,
			];
		}

		foreach ($this->tools as $tool) {
			$payload['tools'][] = [
				'name' => $tool->name,
				'description' => $tool->description,
				'input_schema' => $tool->parameters ?: ['type' => 'object', 'properties' => new \stdClass],
			];
		}

		if ($this->toolChoice !== null) {
			$payload['tool_choice'] = ['type' => 'tool', 'name' => $this->toolChoice];
		}

		if ($this->effort === Effort::None) {
			$payload['thinking'] = ['type' => 'disabled'];
		} elseif ($this->effort !== null) {
			$payload['output_config']['effort'] = match ($this->effort) {
				Effort::Low => 'low',
				Effort::Medium => 'medium',
				Effort::High => 'high',
				Effort::XHigh => 'xhigh',
				Effort::Max => 'max',
			};
		}

		return $payload;
	}


	/**
	 * A plain string while the message is only text; thinking blocks force the block form
	 * and must be returned byte for byte, signature included, in their original position
	 * (interleaved thinking sits between tool calls), or the API answers 400.
	 * @return string|list<mixed>
	 */
	private function buildContent(AIAccess\Chat\Message $message): string|array
	{
		if ($message->isTextOnly()) {
			return $message->getText();
		}

		$first = $blocks = [];
		foreach ($message->getParts() as $part) {
			if ($part instanceof AIAccess\Chat\ReasoningPart) {
				if ($part->provider === ChatResponse::Provider && $part->raw !== null) {
					$blocks[] = $part->raw;
				}
			} elseif ($part instanceof AIAccess\Chat\ToolResultPart) {
				$first[] = array_filter([
					'type' => 'tool_result',
					'tool_use_id' => $part->callId,
					'content' => is_array($part->content) ? AIAccess\Helpers::encodeJson($part->content) : $part->content,
					'is_error' => $part->isError ?: null,
				], fn($value) => $value !== null);
			} elseif ($part instanceof AIAccess\Chat\ToolCallPart) {
				$block = $part->provider === ChatResponse::Provider && $part->raw !== null
					? $part->raw
					: ['type' => 'tool_use', 'id' => $part->callId, 'name' => $part->name, 'input' => $part->arguments];
				// an empty argument list decodes to [], which would serialize back as a JSON
				// array; the API insists input is an object
				if (($block['input'] ?? null) === []) {
					$block['input'] = new \stdClass;
				}
				$blocks[] = $block;
			} elseif ($part instanceof AIAccess\Chat\TextPart) {
				// measured: "text content blocks must be non-empty" is a 400 from the API
				if ($part->text !== '') {
					$blocks[] = ['type' => 'text', 'text' => $part->text];
				}
			} elseif ($part instanceof AIAccess\Media) {
				$blocks[] = [
					'type' => $part->isImage() ? 'image' : 'document',
					'source' => [
						'type' => 'base64',
						'media_type' => $part->getMimeType(),
						'data' => $part->getBase64(),
					],
				];
			} else {
				throw new AIAccess\LogicException('Claude chat cannot send ' . get_debug_type($part) . ' content.');
			}
		}
		// tool_result blocks are rejected unless they lead the turn
		return [...$first, ...$blocks];
	}


	/**
	 * Claude's structured output takes no numeric or size bounds, which getJson() checks
	 * through the Nette schema anyway, and has no form for open maps and tuples at all.
	 * @param  mixed[]  $schema  JSON Schema exported from a Nette schema
	 * @return mixed[]
	 */
	private static function fitSchema(array $schema, string $path = ''): array
	{
		$name = rtrim($path, '.') ?: '(root)';
		if (($schema['additionalProperties'] ?? false) !== false) {
			throw new AIAccess\LogicException("Object '$name' allows additional properties (arrayOf(), otherItems()), which Claude's structured output does not; use structure() or listOf().");
		} elseif (isset($schema['prefixItems'])) {
			throw new AIAccess\LogicException("Array '$name' is a tuple, which Claude's structured output does not support; use listOf() or structure().");
		}

		unset($schema['minimum'], $schema['maximum'], $schema['maxItems'], $schema['minProperties'], $schema['maxProperties']);
		if (($schema['minItems'] ?? 0) > 1) {
			$schema['minItems'] = 1; // the most it accepts
		}
		if (is_array($schema['properties'] ?? null)) { // an empty one is exported as an object
			foreach ($schema['properties'] as $key => $property) {
				$schema['properties'][$key] = self::fitSchema($property, "$path$key.");
			}
		}
		if (is_array($schema['items'] ?? null)) {
			$schema['items'] = self::fitSchema($schema['items'], "{$path}items.");
		}
		foreach ($schema['anyOf'] ?? [] as $i => $variant) {
			$schema['anyOf'][$i] = is_array($variant) ? self::fitSchema($variant, $path) : $variant;
		}
		return $schema;
	}
}
