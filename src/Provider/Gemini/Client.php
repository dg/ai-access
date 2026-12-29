<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\Gemini;

use AIAccess;
use AIAccess\Embedding\Vector;
use AIAccess\Http;
use function count, is_array;


/**
 * Client implementation for accessing Google Gemini API models.
 */
final class Client implements AIAccess\Chat\Service, AIAccess\Embedding\Service, AIAccess\Batch\Service, AIAccess\Image\Service
{
	private string $baseUrl = 'https://generativelanguage.googleapis.com/v1beta/';


	public function __construct(
		private readonly string $apiKey,
		private readonly Http\Client $httpClient = new Http\CurlClient,
		/** used by createChat() and the batch when none is given there */
		private readonly ?string $chatModel = null,
		/** the same for generateImage() and image batch requests */
		private readonly ?string $imageModel = null,
		/** the same for calculateEmbeddings() */
		private readonly ?string $embeddingModel = null,
	) {
	}


	public function createChat(?string $model = null): Chat
	{
		$model ??= $this->chatModel ?? throw new AIAccess\LogicException('No chat model given and the client has no default one.');
		return new Chat($this, $model);
	}


	/**
	 * Lists models offered by the provider, following pagination.
	 * @return list<AIAccess\Model>
	 */
	public function listModels(): array
	{
		$res = [];
		$token = null;
		do {
			$response = $this->callApi('models?pageSize=200' . ($token === null ? '' : '&pageToken=' . urlencode($token)));
			foreach ($response['models'] ?? [] as $model) {
				if (isset($model['name'])) {
					$res[] = new AIAccess\Model(preg_replace('~^models/~', '', $model['name']), $model);
				}
			}
			$token = $response['nextPageToken'] ?? null;
		} while ($token !== null);
		return $res;
	}


	/**
	 * Stores a large beginning of a prompt on the server, so that requests naming it through
	 * Chat::setCachedContent() read it at the price of cached input. Gemini's automatic caching
	 * promises no hit, this one does. The storage is paid by the hour.
	 * @param  int  $ttl  seconds until the server drops it
	 * @return string  name of the stored content
	 * @throws AIAccess\ServiceException
	 */
	public function createCachedContent(
		string $content,
		?string $systemInstruction = null,
		int $ttl = 3600,
		?string $model = null,
	): string
	{
		$model ??= $this->chatModel ?? throw new AIAccess\LogicException('No chat model given and the client has no default one.');
		$payload = [
			'model' => "models/$model",
			'contents' => [['role' => 'user', 'parts' => [['text' => $content]]]],
			'ttl' => $ttl . 's',
		];
		if ($systemInstruction !== null) {
			$payload['systemInstruction'] = ['parts' => [['text' => $systemInstruction]]];
		}

		return AIAccess\Helpers::expectString($this->callApi('cachedContents', $payload)['name'] ?? null, 'name');
	}


	/**
	 * @throws AIAccess\ServiceException
	 */
	public function deleteCachedContent(string $name): void
	{
		$this->readResponse($this->httpClient->fetch(
			$this->baseUrl . $name,
			headers: ['x-goog-api-key' => $this->apiKey],
			method: 'DELETE',
		));
	}


	public function createBatch(): Batch
	{
		return new Batch($this, $this->chatModel, $this->imageModel);
	}


	/**
	 * Creates a batch job out of request payloads keyed by custom id. The model sits in the
	 * endpoint rather than in each request, hence one batch, one model.
	 * @param  array<string, mixed[]>  $payloads
	 * @throws AIAccess\ServiceException
	 * @internal
	 */
	public function submitBatch(string $model, array $payloads): BatchResponse
	{
		$requests = [];
		foreach ($payloads as $customId => $payload) {
			$requests[] = [
				// a nested request repeats the model even though the endpoint carries it,
				// the same way countTokens has to
				'request' => ['model' => "models/$model"] + $payload,
				'metadata' => ['key' => (string) $customId], // digits alone are an integer as an array key
			];
		}

		$response = $this->callApi("models/$model:batchGenerateContent", [
			// the double nesting under inputConfig.requests.requests is not a typo
			'batch' => ['inputConfig' => ['requests' => ['requests' => $requests]]],
		]);
		return new BatchResponse($this, $response);
	}


	/**
	 * Lists existing batch jobs.
	 * @return \Generator<BatchResponse>
	 * @throws AIAccess\ServiceException
	 */
	public function listBatches(): \Generator
	{
		$token = null;
		do {
			$params = $token === null ? [] : ['pageToken' => $token];
			$response = $this->callApi('batches' . ($params ? '?' . http_build_query($params) : ''));
			// a batch is a long-running operation, hence the key
			foreach ($response['operations'] ?? $response['batches'] ?? [] as $batchData) {
				yield new BatchResponse($this, $batchData);
			}
			$token = $response['nextPageToken'] ?? null;
		} while ($token !== null);
	}


	public function retrieveBatch(string $id): BatchResponse
	{
		return new BatchResponse($this, $this->callApi($this->batchPath($id)));
	}


	/**
	 * Gemini cancels a finished job too and throws its answers away, so check the status first.
	 */
	public function cancelBatch(string $id): bool
	{
		// the endpoint answers with an empty body, so anything but an exception is a success;
		// an empty array still makes this a POST
		$this->callApi($this->batchPath($id) . ':cancel', []);
		return true;
	}


	/**
	 * Ids come back as "batches/xyz" and are used as such; a bare id is accepted too.
	 */
	private function batchPath(string $id): string
	{
		return str_starts_with($id, 'batches/') ? $id : "batches/$id";
	}


	/**
	 * Generates an image. Gemini has no separate image endpoint: an image model is asked
	 * through the ordinary chat one, and references are simply part of the prompt.
	 * @param  list<AIAccess\Media>  $references  images to work from
	 * @param  ?string  $aspectRatio  e.g. '1:1', '16:9' or '9:16'
	 * @param  ?string  $imageSize  '1K', '2K' or '4K'; the flash-lite model draws 1K only
	 */
	public function generateImage(
		string $prompt,
		?string $model = null,
		array $references = [],
		?string $aspectRatio = null,
		?string $imageSize = null,
	): AIAccess\Media
	{
		$model ??= $this->imageModel ?? throw new AIAccess\LogicException('No image model given and the client has no default one.');
		$request = (new ImageRequest($this, $prompt, $model))
			->setOptions(aspectRatio: $aspectRatio, imageSize: $imageSize);
		foreach ($references as $reference) {
			$request->addReference($reference);
		}
		return $request->generate();
	}


	/**
	 * Calculates embeddings using Gemini models via the batch endpoint.
	 * @param  list<string>  $input
	 * @param  ?string  $taskType Optional task type hint (e.g., RETRIEVAL_QUERY, RETRIEVAL_DOCUMENT)
	 * @param  ?string  $title Optional title if taskType is RETRIEVAL_DOCUMENT
	 * @param  ?int  $outputDimensionality Optional request for specific embedding dimensions
	 * @return list<Vector>
	 */
	public function calculateEmbeddings(
		array $input,
		?string $model = null,
		?string $taskType = null,
		?string $title = null,
		?int $outputDimensionality = null,
	): array
	{
		$model ??= $this->embeddingModel ?? throw new AIAccess\LogicException('No embedding model given and the client has no default one.');
		if (!$input) {
			throw new AIAccess\LogicException('Input cannot be empty.');
		}
		if ($title !== null && $taskType !== 'RETRIEVAL_DOCUMENT') {
			throw new AIAccess\LogicException("The 'title' parameter requires taskType RETRIEVAL_DOCUMENT.");
		}

		$config = array_filter([
			'taskType' => $taskType,
			'title' => $title,
			'outputDimensionality' => $outputDimensionality,
		], fn($v) => $v !== null);

		$requests = [];
		foreach ($input as $text) {
			if ($text === '') {
				throw new AIAccess\LogicException('All input elements must be non-empty strings.');
			}
			$request = ['model' => "models/$model", 'content' => ['parts' => [['text' => $text]]]];
			if ($config) {
				$request['embedContentConfig'] = $config;
			}
			$requests[] = $request;
		}

		$response = $this->callApi("models/{$model}:batchEmbedContents", ['requests' => $requests]);
		$results = [];
		if (is_array($response['embeddings'] ?? null)) {
			foreach ($response['embeddings'] as $index => $data) {
				if (is_array($values = $data['values'] ?? null)) {
					/** @var list<float> $values */
					$results[$index] = new Vector($values);
				}
			}
		}

		if (count($results) !== count($input)) {
			throw new AIAccess\UnexpectedResponseException(
				'Number of returned embeddings (' . count($results) . ') does not match the number of inputs (' . count($input) . ').',
			);
		}
		return array_values($results);
	}


	/**
	 * Sets or updates client-wide options.
	 * @param  ?string  $customBaseUrl Override the base API URL. Null leaves current setting unchanged.
	 */
	public function setOptions(
		?string $customBaseUrl = null,
	): static
	{
		if ($customBaseUrl !== null) {
			$this->baseUrl = rtrim($customBaseUrl, '/') . '/';
		}
		return $this;
	}


	/**
	 * @param  ?mixed[]  $payload
	 * @return mixed[]
	 * @throws AIAccess\ServiceException
	 * @internal
	 */
	public function callApi(string $endpoint, ?array $payload = null): array
	{
		return $this->readResponse($this->httpClient->fetch($this->baseUrl . $endpoint, $payload, ['x-goog-api-key' => $this->apiKey]));
	}


	/**
	 * @return mixed[]
	 * @throws AIAccess\ServiceException
	 */
	private function readResponse(Http\Response $response): array
	{
		$data = $response->getData();

		if ($response->getStatusCode() >= 300) {
			$errorMessage = $data['error']['message'] ?? "Gemini API error (HTTP {$response->getStatusCode()})";
			throw new AIAccess\ApiException($errorMessage, $response->getStatusCode());
		}

		return is_array($data)
			? $data
			: throw new AIAccess\CommunicationException('Invalid JSON response from Gemini API');
	}


	/**
	 * Streams a request, handing raw SSE bytes to $onChunk. Streaming is a separate endpoint
	 * here, not a flag in the payload.
	 * @param  mixed[]  $payload
	 * @param  \Closure(string): (bool|null)  $onChunk
	 * @throws AIAccess\ServiceException
	 * @internal
	 */
	public function callApiStream(string $endpoint, array $payload, \Closure $onChunk): void
	{
		$response = $this->httpClient->fetch(
			$this->baseUrl . $endpoint,
			$payload,
			['x-goog-api-key' => $this->apiKey],
			onChunk: $onChunk,
		);
		if ($response->getStatusCode() >= 300) {
			$data = $response->getData();
			throw new AIAccess\ApiException(
				$data['error']['message'] ?? "Gemini API error (HTTP {$response->getStatusCode()})",
				$response->getStatusCode(),
			);
		}
	}
}
