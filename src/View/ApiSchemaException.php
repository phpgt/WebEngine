<?php
namespace GT\WebEngine\View;

use GT\Http\ResponseStatusException\ResponseStatusException;

class ApiSchemaException extends ResponseStatusException {
	/** @param array<string, string> $errors */
	public function __construct(
		public readonly string $errorCode,
		string $message,
		private readonly int $status,
		public readonly array $errors = [],
		public readonly ?\Throwable $cause = null,
	) {
		parent::__construct($message);
	}

	public function getHttpCode():int {
		return $this->status;
	}
}
