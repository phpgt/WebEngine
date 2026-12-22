<?php
namespace GT\WebEngine\Dispatch;

use Closure;
use GT\Http\Header\ResponseHeaders;
use GT\Http\Response;

class HeaderManager {
	/**
	 * @param array<string, array<string>> $headers
	 * @param list<string> $nativeHeaders
	 * @return array<string, array<string>>
	 */
	public function applyDefaults(array $headers, string $defaults, array $nativeHeaders = []):array {
		if(trim($defaults) === "") {
			return $headers;
		}
		$existingNames = array_fill_keys(array_map(strtolower(...), array_keys($headers)), true);
		foreach($nativeHeaders as $line) {
			$name = trim(explode(":", $line, 2)[0]);
			$existingNames[strtolower($name)] = true;
		}
		foreach($this->parseDefaults($defaults) as [$name, $value]) {
			if(!isset($existingNames[strtolower($name)])) {
				$headers[$name] = [$value];
			}
		}
		return $headers;
	}

	/** @return array<string, array{string, string}> */
	private function parseDefaults(string $defaults):array {
		$headerName = "[!#$%&'*+.^_`|~0-9A-Za-z-]+";
		$quoted = <<<'REGEX'
"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'
REGEX;
		// Separate headers while retaining CSP directives and quoted semicolons.
		$separator = '/(?:' . $quoted . ')(*SKIP)(*F)|;[ \t]*(?=' . $headerName . '[ \t]*:)/';
		$headers = [];
		foreach(preg_split($separator, $defaults) ?: [] as $entry) {
			if(preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $entry)) {
				continue;
			}
			$parts = explode(":", $entry, 2);
			$name = trim($parts[0]);
			if(count($parts) !== 2 || !preg_match('/^' . $headerName . '$/D', $name)) {
				continue;
			}
			$headers[strtolower($name)] = [$name, trim($parts[1])];
		}
		return $headers;
	}

	public function applyWithHeader(ResponseHeaders $responseHeaders, Closure $withHeaderCallback):?Response {
		$response = null;

		foreach($responseHeaders->asArray() as $name => $value) {
			$response = $withHeaderCallback($name, $value);
		}

		return $response;
	}
}
