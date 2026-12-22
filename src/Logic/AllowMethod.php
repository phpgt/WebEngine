<?php
namespace GT\WebEngine\Logic;

use Attribute;

#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
class AllowMethod {
	/** @var list<string> */
	public readonly array $methods;

	public function __construct(string ...$methods) {
		$this->methods = array_values(array_map(strtoupper(...), $methods));
	}
}
