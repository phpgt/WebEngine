<?php
namespace GT\WebEngine\Dispatch;

use GT\Http\Header\ResponseHeaders;
use GT\Http\Request;
use GT\Http\Response;
use GT\Http\StatusCode;

/** Checks browser preflights against the explicitly configured CORS policy. */
readonly class CorsPreflight {
	public function __construct(private ResponseHeaders $headers) {}

	public function createResponse(Request $request):?Response {
		if($request->getMethod() !== "OPTIONS"
		|| !$request->hasHeader("Origin")
		|| !$request->hasHeader("Access-Control-Request-Method")) {
			return null;
		}

		$status = $this->isAllowed($request) ? StatusCode::NO_CONTENT : StatusCode::FORBIDDEN;
		$headers = clone $this->headers;
		$vary = $this->values("Vary");

		if(!in_array("*", $vary, true)) {
			foreach(["Origin", "Access-Control-Request-Method", "Access-Control-Request-Headers"] as $name) {
				if(!in_array(strtolower($name), array_map(strtolower(...), $vary), true)) {
					$vary[] = $name;
				}
			}
		}

		$headers->set("Vary", implode(", ", $vary));

		return new Response($status, $headers, $request);
	}

	private function isAllowed(Request $request):bool {
		$origin = trim($request->getHeaderLine("Origin"));
		$allowedOrigin = $this->headers->get("Access-Control-Allow-Origin")?->getValue() ?? "";
		if($origin === "" || ($allowedOrigin !== "*" && $origin !== $allowedOrigin)) {
			return false;
		}

		if($allowedOrigin === "*" && $this->headers->get("Access-Control-Allow-Credentials")?->getValue() === "true") {
			return false;
		}

		$method = trim($request->getHeaderLine("Access-Control-Request-Method"));
		if($method === "" || !in_array($method, $this->values("Access-Control-Allow-Methods"), true)) {
			return false;
		}

		$requestedHeaders = trim($request->getHeaderLine("Access-Control-Request-Headers"));
		if($requestedHeaders === "") {
			return true;
		}

		$allowedHeaders = array_map(strtolower(...), $this->values("Access-Control-Allow-Headers"));
		foreach(explode(",", $requestedHeaders) as $name) {
			$name = strtolower(trim($name));
			if($name === "" || !in_array($name, $allowedHeaders, true)) {
				return false;
			}
		}

		return true;
	}

	/** @return list<string> */
	private function values(string $name):array {
		$value = $this->headers->get($name)?->getValue() ?? "";
		return $value === "" ? [] : array_map(trim(...), explode(",", $value));
	}
}
