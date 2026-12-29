<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Provider\Claude;

use AIAccess;


/**
 * Service responsible for creating and managing Claude Batch API jobs.
 */
final class Batch implements AIAccess\Batch\Batch
{
	/** @var array<string, Chat> */
	private array $chats = [];


	public function __construct(
		private readonly Client $client,
		private readonly ?string $chatModel = null,
	) {
	}


	public function addChat(string $customId, ?string $model = null): Chat
	{
		$model ??= $this->chatModel ?? throw new AIAccess\LogicException('No chat model given and the client has no default one.');
		if (isset($this->chats[$customId])) {
			throw new AIAccess\LogicException("Request with custom ID '{$customId}' already exists in this batch.");
		}
		return $this->chats[$customId] = new Chat($this->client, $model);
	}


	public function submit(): BatchResponse
	{
		if (!$this->chats) {
			throw new AIAccess\LogicException('Cannot submit batch job: No requests added.');
		}

		$requests = [];
		foreach ($this->chats as $customId => $chat) {
			$requests[] = [
				'custom_id' => (string) $customId, // digits alone are an integer as an array key
				'params' => $chat->buildPayload(),
			];
		}

		$payload = [
			'requests' => $requests,
		];
		$response = $this->client->callApi('v1/messages/batches', $payload);
		return new BatchResponse($this->client, $response);
	}
}
