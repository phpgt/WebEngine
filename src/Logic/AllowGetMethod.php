<?php
namespace GT\WebEngine\Logic;

use Attribute;

/** Allows GET and POST requests. GET requests do not receive CSRF verification. */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_METHOD)]
class AllowGetMethod extends AllowMethod {
	public function __construct() {
		parent::__construct("GET", "POST");
	}
}
