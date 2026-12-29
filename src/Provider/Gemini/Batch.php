<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\Gemini;

use AIAccess;


/**
 * Service responsible for creating and managing Gemini batch jobs.
 */
final class Batch implements AIAccess\Batch\Batch
{
	/** @var array<string, Chat|ImageRequest> */
	private array $requests = [];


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
	 * gets back. Gemini draws through the ordinary chat endpoint, so pictures and chats can
	 * share a job as long as they share a model.
	 */
	public function addImageRequest(string $customId, string $prompt, ?string $model = null): ImageRequest
	{
		$this->checkNew($model ??= $this->imageModel ?? throw new AIAccess\LogicException(
			'No image model given and the client has no default one.',
		), $customId);
		return $this->requests[$customId] = new ImageRequest($this->client, $prompt, $model);
	}


	public function submit(): BatchResponse
	{
		if (!$this->requests) {
			throw new AIAccess\LogicException('Cannot submit batch job: No requests added.');
		}

		$payloads = [];
		foreach ($this->requests as $customId => $request) {
			$model = $request->getModel();
			$this->checkModel($model); // setModel() may have changed it since the request was added
			$payloads[$customId] = $request->buildPayload();
		}

		return $this->client->submitBatch($model, $payloads);
	}


	private function checkNew(string $model, string $customId): void
	{
		if (isset($this->requests[$customId])) {
			throw new AIAccess\LogicException("Request with custom ID '$customId' already exists in this batch.");
		}
		$this->checkModel($model);
	}


	/**
	 * One job is one model: it is a part of the endpoint here, not of the individual request.
	 */
	private function checkModel(string $model): void
	{
		$first = reset($this->requests);
		if ($first && $first->getModel() !== $model) {
			throw new AIAccess\LogicException("A batch runs on a single model, got '{$first->getModel()}' and '$model'.");
		}
	}
}
