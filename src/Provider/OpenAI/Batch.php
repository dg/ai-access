<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\OpenAI;

use AIAccess;
use function count;


/**
 * Service responsible for creating and managing OpenAI Batch API jobs.
 */
final class Batch implements AIAccess\Batch\Batch
{
	/** @var array<string, Chat|ImageRequest> */
	private array $requests = [];

	/** @var mixed[]|null */
	private ?array $metadata = null;


	public function __construct(
		private readonly Client $client,
		private readonly ?string $chatModel = null,
		private readonly ?string $imageModel = null,
	) {
	}


	public function addChat(string $customId, ?string $model = null): Chat
	{
		$this->checkNew($model ??= $this->chatModel ?? throw new AIAccess\LogicException(
			'No chat model given and the client has no default one.',
		), $customId);
		return $this->requests[$customId] = new Chat($this->client, $model);
	}


	/**
	 * Adds a request for an image to be generated - not an image, which is what the batch
	 * gets back. Pictures and chats cannot travel in one job, see submit().
	 */
	public function addImageRequest(string $customId, string $prompt, ?string $model = null): ImageRequest
	{
		$this->checkNew($model ??= $this->imageModel ?? throw new AIAccess\LogicException(
			'No image model given and the client has no default one.',
		), $customId);
		return $this->requests[$customId] = new ImageRequest($this->client, $prompt, $model);
	}


	/**
	 * Sets metadata for the batch job.
	 * @param  mixed[]  $metadata
	 */
	public function setMetadata(array $metadata): static
	{
		$this->metadata = $metadata;
		return $this;
	}


	public function submit(): BatchResponse
	{
		if (!$this->requests) {
			throw new AIAccess\LogicException('Cannot submit batch job: No requests added.');
		}

		// one job declares one endpoint, which is what keeps chats apart from pictures and
		// generating apart from editing; measured, the API kills the whole job otherwise
		$urls = array_unique(array_map($this->urlOf(...), $this->requests));
		if (count($urls) > 1) {
			throw new AIAccess\LogicException('A batch runs on a single endpoint, got ' . implode(' and ', $urls) . '.');
		}
		foreach ($this->requests as $request) {
			$this->checkModel($request->getModel()); // setModel() may have changed it since the request was added
		}

		return $this->client->submitBatch(reset($urls), $this->buildLines(), $this->metadata);
	}


	private function checkNew(string $model, string $customId): void
	{
		if (isset($this->requests[$customId])) {
			throw new AIAccess\LogicException("Request with custom ID '{$customId}' already exists in this batch.");
		}
		$this->checkModel($model);
	}


	/**
	 * One input file is one model: the API validates it and fails the whole job.
	 */
	private function checkModel(string $model): void
	{
		$first = reset($this->requests);
		if ($first && $first->getModel() !== $model) {
			throw new AIAccess\LogicException("A batch runs on a single model, got '{$first->getModel()}' and '$model'.");
		}
	}


	private function urlOf(Chat|ImageRequest $request): string
	{
		return $request instanceof Chat ? '/v1/responses' : $request->getBatchUrl();
	}


	/** @return \Generator<string> */
	private function buildLines(): \Generator
	{
		foreach ($this->requests as $customId => $request) {
			yield AIAccess\Helpers::encodeJson([
				'custom_id' => (string) $customId, // digits alone are an integer as an array key
				'method' => 'POST',
				'url' => $this->urlOf($request),
				'body' => $request->buildPayload(),
			]);
		}
	}
}
