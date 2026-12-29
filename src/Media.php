<?php declare(strict_types=1);

/**
 * This file is part of the AI Access library (https://ai-access.deegee.dev)
 * Copyright (c) 2024 David Grudl (https://davidgrudl.com)
 */

namespace AIAccess;


/**
 * Binary media content (an image, a PDF, ...) together with its mime type.
 */
final class Media implements Chat\Part
{
	private ?string $base64 = null;
	private ?string $provider = null;

	/** @var mixed[] */
	private array $extra = [];


	/**
	 * @param  ?string  $provider  who issued the media, the only one $extra is sent back to
	 * @param  mixed[]  $extra  what came beside the media, such as a signature
	 */
	public function __construct(
		private readonly string $data,
		private readonly string $mimeType,
		/** @var ?mixed[] */
		private readonly ?array $rawResponse = null,
		private readonly ?string $fileName = null,
		?string $provider = null,
		array $extra = [],
	) {
		// not promoted: the defaults stand in for what a history stored by an older version lacks
		$this->provider = $provider;
		$this->extra = $extra;
	}


	public static function fromFile(string $path): static
	{
		$data = @file_get_contents($path); // @ is escalated to exception
		if ($data === false) {
			throw new IOException("Cannot read file '$path'.");
		}
		$mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
		return new static($data, $mime === false ? 'application/octet-stream' : $mime, fileName: basename($path));
	}


	public static function fromBinary(string $data, string $mimeType, ?string $fileName = null): static
	{
		return new static($data, $mimeType, fileName: $fileName);
	}


	public function isImage(): bool
	{
		return str_starts_with($this->mimeType, 'image/');
	}


	/**
	 * Name to show the model; documents need one, so a generic one stands in when unknown.
	 */
	public function getFileName(): string
	{
		// a structured subtype like application/vnd.* hides no extension in its first word
		$subtype = explode('/', $this->mimeType)[1] ?? '';
		return $this->fileName ?? 'file.' . (preg_match('~^[a-z0-9]+(?=$|\+)~i', $subtype, $m) ? $m[0] : 'bin');
	}


	public function getData(): string
	{
		return $this->data;
	}


	public function getMimeType(): string
	{
		return $this->mimeType;
	}


	public function getBase64(): string
	{
		return $this->base64 ??= base64_encode($this->data);
	}


	public function save(string $path): void
	{
		if (@file_put_contents($path, $this->data) === false) { // @ is escalated to exception
			throw new IOException("Cannot write file '$path'.");
		}
	}


	/** @return ?mixed[] */
	public function getRawResponse(): ?array
	{
		return $this->rawResponse;
	}


	/**
	 * What the given provider sent beside the media and wants back with it.
	 * @return mixed[]
	 * @internal
	 */
	public function getExtra(string $provider): array
	{
		return $this->provider === $provider ? $this->extra : [];
	}
}
