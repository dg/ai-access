<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess\Chat;

use AIAccess\Helpers;


final readonly class Usage
{
	public function __construct(
		public ?int $inputTokens = null,
		public ?int $outputTokens = null,
		public ?int $reasoningTokens = null,
		public ?int $cacheReadTokens = null,
		public ?int $cacheWriteTokens = null,
		/** @var mixed[] */
		public array $raw = [],
		/** as the provider reports it; without it the total is the input and the output */
		private ?int $totalTokens = null,
	) {
	}


	/**
	 * All the tokens spent. The other counts cannot be simply added up, because one provider holds
	 * the reasoning or the cached tokens in the output and the input, and another beside them.
	 */
	public function getTotalTokens(): ?int
	{
		return $this->totalTokens ?? Helpers::sumOrNull($this->inputTokens, $this->outputTokens);
	}


	/**
	 * Adds up two usages component by component. The raw data of a sum would be
	 * meaningless, so it is dropped.
	 */
	public function add(self $other): self
	{
		return new self(
			inputTokens: Helpers::sumOrNull($this->inputTokens, $other->inputTokens),
			outputTokens: Helpers::sumOrNull($this->outputTokens, $other->outputTokens),
			reasoningTokens: Helpers::sumOrNull($this->reasoningTokens, $other->reasoningTokens),
			cacheReadTokens: Helpers::sumOrNull($this->cacheReadTokens, $other->cacheReadTokens),
			cacheWriteTokens: Helpers::sumOrNull($this->cacheWriteTokens, $other->cacheWriteTokens),
			totalTokens: Helpers::sumOrNull($this->getTotalTokens(), $other->getTotalTokens()),
		);
	}
}
