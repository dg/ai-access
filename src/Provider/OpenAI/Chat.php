<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\OpenAI;

use AIAccess;
use AIAccess\Chat\{Effort, Role};
use Nette\Schema\Elements\Structure;
use function count, is_array;


/**
 * OpenAI implementation of a chat session state container.
 */
final class Chat extends AIAccess\Chat\Chat
{
	/** @var mixed[] */
	private array $options = [];

	/** @var mixed[]|Structure|null */
	private array|Structure|null $responseSchema = null;


	public function __construct(
		private readonly Client $client,
		string $model,
	) {
		$this->setModel($model);
	}


	/**
	 * Sets options specific to this OpenAI chat session. Options win over what the dedicated
	 * setters build: a format in $text overrides setResponseSchema(), an effort in $reasoning setEffort().
	 * @param  ?int  $maxOutputTokens  An upper bound for tokens in the response (minimum 16).
	 * @param  ?float  $temperature  Sampling temperature (0–2). Rejected by GPT-5.1 and later unless reasoning effort is none.
	 * @param  ?float  $topP  Nucleus sampling parameter. Same restriction as temperature.
	 * @param  ?array<string, string|int|bool>  $metadata  Optional metadata (map of up to 16 key-value pairs).
	 * @param  ?bool  $parallelToolCalls  Whether to allow parallel tool calls.
	 * @param  ?string $previousResponseId The ID of the previous response for multi-turn conversations.
	 * @param  ?mixed[]  $reasoning  Configuration options for reasoning models.
	 * @param  ?bool  $store  Whether to store the generated model response. Defaults to true on the API side.
	 * @param  ?mixed[]  $text  Configuration options for text response formatting.
	 * @param  ?string[]  $include  Specify additional output data to include.
	 */
	public function setOptions(
		?int $maxOutputTokens = null,
		?float $temperature = null,
		?float $topP = null,
		?array $metadata = null,
		?bool $parallelToolCalls = null,
		?string $previousResponseId = null,
		?array $reasoning = null,
		?bool $store = null,
		?array $text = null,
		?array $include = null,
	): static
	{
		$this->options = [...$this->options, ...array_filter(
			[
				'max_output_tokens' => $maxOutputTokens,
				'temperature' => $temperature,
				'top_p' => $topP,
				'metadata' => $metadata,
				'parallel_tool_calls' => $parallelToolCalls,
				'previous_response_id' => $previousResponseId,
				'reasoning' => $reasoning,
				'store' => $store,
				'text' => $text,
				'include' => $include,
			],
			fn($value) => $value !== null,
		)];
		return $this;
	}


	/**
	 * Constrains the answer to the given JSON Schema. Read the result with Response::getJson().
	 * Sent with strict mode on, so the schema must meet its rules: every property required,
	 * additionalProperties: false.
	 * @param  mixed[]|Structure  $schema  JSON Schema, or a Nette schema that also validates and casts the answer
	 */
	public function setResponseSchema(array|Structure $schema): static
	{
		if ($schema instanceof Structure) {
			AIAccess\Helpers::assertStrictSchema(AIAccess\Helpers::exportSchema($schema));
		}
		$this->responseSchema = $schema;
		return $this;
	}


	protected function generateResponse(): ChatResponse
	{
		$response = $this->client->callApi('responses', $this->buildPayload());
		$this->checkResponse($response);
		return new ChatResponse($response, schema: $this->getSentSchema());
	}


	protected function generateStreamResponse(\Closure $onDelta): ChatResponse
	{
		$accumulator = new StreamAccumulator;
		$stopped = AIAccess\Http\SseStream::consume(
			fn(\Closure $onChunk) => $this->client->callApiStream('responses', $this->buildPayload(), $onChunk),
			fn(?string $name, string $json) => $accumulator->event($name, $json, $onDelta),
		);

		if (!$stopped && !$accumulator->isTerminated()) {
			// without the terminal event a quiet death would read as a complete answer
			throw new AIAccess\CommunicationException('The stream ended without a terminal event; the answer may be incomplete.');
		}
		$response = $accumulator->getResponse();
		if (!$stopped) {
			$this->checkResponse($response);
		}
		return new ChatResponse($response, cancelled: $stopped, schema: $this->getSentSchema());
	}


	/**
	 * Generation can fail inside HTTP 200, and it does so in a stream as well: the terminal
	 * event then carries the error instead of an answer.
	 * @param  mixed[]  $response
	 */
	private function checkResponse(array $response): void
	{
		if (!isset($response['status']) && !isset($response['output'])) {
			// something else than the API has answered, a proxy for example
			AIAccess\Helpers::checkError($response);
			throw new AIAccess\UnexpectedResponseException('The response carries neither a status nor an output.');

		} elseif (($response['status'] ?? null) === 'failed') {
			$error = $response['error'] ?? [];
			throw new AIAccess\ApiException(($error['message'] ?? 'Response generation failed')
				. (isset($error['code']) ? " ({$error['code']})" : ''));
		}
	}


	/**
	 * Builds the payload for the OpenAI API responses request.
	 * @return mixed[]
	 * @internal
	 */
	public function buildPayload(): array
	{
		if (empty($this->messages)) {
			throw new AIAccess\LogicException('Cannot send request with empty message history.');
		}

		$input = [];
		foreach ($this->messages as $message) {
			$this->appendMessage($input, $message, match ($message->getRole()) {
				Role::User, Role::Tool => 'user',
				Role::Model => 'assistant',
			});
		}

		$payload = [
			'model' => $this->model,
			'input' => $input,
		];

		if ($this->systemInstruction !== null) {
			$payload['instructions'] = $this->systemInstruction;
		}

		foreach ($this->tools as $tool) {
			// flat here, unlike the chat/completions dialect where it nests under "function";
			// strict goes out even when false, because the API defaults to true
			$payload['tools'][] = [
				'type' => 'function',
				'name' => $tool->name,
				'description' => $tool->description,
				'parameters' => $tool->parameters ?: AIAccess\Helpers::createEmptySchema($tool->strict),
				'strict' => $tool->strict,
			];
		}

		if ($this->toolChoice !== null) {
			$payload['tool_choice'] = ['type' => 'function', 'name' => $this->toolChoice];
		}

		$payload = [...$payload, ...$this->options];

		if ($this->effort !== null) {
			$payload['reasoning']['effort'] ??= match ($this->effort) {
				Effort::None => 'none',
				Effort::Low => 'low',
				Effort::Medium => 'medium',
				Effort::High => 'high',
				Effort::XHigh => 'xhigh',
				Effort::Max => 'max',
			};
		}

		if (($schema = $this->getSentSchema()) !== null) {
			$payload['text']['format'] = [
				'type' => 'json_schema',
				'name' => 'response',
				'schema' => AIAccess\Helpers::exportSchema($schema),
				'strict' => true,
			];
		}

		// without store the reasoning items exist nowhere server-side, so their encrypted copy
		// must travel with the answer, or tool loops on reasoning models break with a 400
		if (($payload['store'] ?? true) === false) {
			$payload['include'] = array_values(array_unique([
				...$payload['include'] ?? [],
				'reasoning.encrypted_content',
			]));
		}

		return $payload;
	}


	/**
	 * The schema that goes out and judges the answer; a format given in the options replaces it.
	 * @return mixed[]|Structure|null
	 */
	private function getSentSchema(): array|Structure|null
	{
		return isset($this->options['text']['format']) ? null : $this->responseSchema;
	}


	/**
	 * Input is a flat item list, so one message can expand into several items, and they must
	 * keep the order the parts came in: a reasoning item names the item that has to follow it,
	 * so text collected before one goes out ahead of it rather than at the end of the message.
	 * @param  list<mixed>  $input
	 */
	private function appendMessage(array &$input, AIAccess\Chat\Message $message, string $role): void
	{
		if ($message->isTextOnly()) {
			if (($text = $message->getText()) !== '') {
				$input[] = ['role' => $role, 'content' => $text];
			}
			return;
		}

		$content = [];
		foreach ($message->getParts() as $part) {
			if ($part instanceof AIAccess\Chat\ReasoningPart) {
				$this->flushContent($input, $content, $role);
				// with store on (the default) the server resolves the item by its id, so the raw
				// item is replayed as is; without it only an encrypted_content copy can travel
				if ($part->provider === ChatResponse::Provider && $part->raw !== null
					&& (isset($part->raw['encrypted_content']) || ($this->options['store'] ?? true) !== false)
				) {
					$input[] = $part->raw;
				}
			} elseif ($part instanceof AIAccess\Chat\ToolCallPart) {
				$this->flushContent($input, $content, $role);
				$input[] = $part->provider === ChatResponse::Provider && $part->raw !== null
					? $part->raw
					: [
						'type' => 'function_call',
						'call_id' => $part->callId,
						'name' => $part->name,
						// [] would serialize as a JSON array, and arguments must be an object
						'arguments' => $part->arguments ? AIAccess\Helpers::encodeJson($part->arguments) : '{}',
					];
			} elseif ($part instanceof AIAccess\Chat\ToolResultPart) {
				$this->flushContent($input, $content, $role);
				// there is no error flag here, so the model has to read it in the text
				$input[] = [
					'type' => 'function_call_output',
					'call_id' => $part->callId,
					'output' => ($part->isError ? 'ERROR: ' : '')
						. (is_array($part->content) ? AIAccess\Helpers::encodeJson($part->content) : $part->content),
				];
			} elseif ($part instanceof AIAccess\Chat\TextPart) {
				// the answer side of the history speaks in output_text; input_text there is a 400
				$content[] = ['type' => $role === 'assistant' ? 'output_text' : 'input_text', 'text' => $part->text];
			} elseif ($part instanceof AIAccess\Media) {
				$content[] = $part->isImage()
					? ['type' => 'input_image', 'image_url' => $this->dataUri($part)]
					: ['type' => 'input_file', 'filename' => $part->getFileName(), 'file_data' => $this->dataUri($part)];
			} else {
				throw new AIAccess\LogicException('OpenAI chat cannot send ' . get_debug_type($part) . ' content.');
			}
		}

		$this->flushContent($input, $content, $role);
	}


	/**
	 * Turns the text and media piled up so far into an item of their own, so that a standalone
	 * item that follows them does not jump ahead of them. Empty text is left out on the way.
	 * @param  list<mixed>  $input
	 * @param  list<mixed>  $content
	 */
	private function flushContent(array &$input, array &$content, string $role): void
	{
		// an empty text block carries nothing on the wire, and an item made of one alone
		// is the empty content the API rejects
		$content = array_values(array_filter($content, fn($item) => !isset($item['text']) || $item['text'] !== ''));
		if (!$content) {
			return;
		}

		// a plain string says the same thing as a lone text block and keeps the payload smaller
		$input[] = [
			'role' => $role,
			'content' => count($content) === 1 && $content[0]['type'] !== 'input_image' && $content[0]['type'] !== 'input_file'
				? $content[0]['text']
				: $content,
		];
		$content = [];
	}


	private function dataUri(AIAccess\Media $media): string
	{
		return 'data:' . $media->getMimeType() . ';base64,' . $media->getBase64();
	}
}
