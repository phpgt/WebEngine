<?php
namespace GT\WebEngine\Test\Dispatch;

use GT\Http\Header\ResponseHeaders;
use GT\WebEngine\Dispatch\HeaderManager;
use PHPUnit\Framework\TestCase;

class HeaderManagerTest extends TestCase {
	public function testApplyDefaults_emptySettingPreservesExistingHeaders():void {
		$headers = ["X-Existing" => ["first", "second"], "Set-Cookie" => ["a=1", "b=2"]];
		$sut = new HeaderManager();

		$actualHeaders = $sut->applyDefaults($headers, "");

		self::assertSame($headers, $actualHeaders);
	}

	public function testApplyDefaults_addsConfiguredHeaders():void {
		$sut = new HeaderManager();

		$headers = $sut->applyDefaults([], "Access-Control-Allow-Origin: https://client.example; X-Content-Type-Options: nosniff");

		self::assertSame([
			"Access-Control-Allow-Origin" => ["https://client.example"],
			"X-Content-Type-Options" => ["nosniff"],
		], $headers);
	}

	public function testApplyDefaults_responseHeadersOverrideDefaultsIgnoringCase():void {
		$headers = ["access-control-allow-origin" => ["https://override.example"]];
		$sut = new HeaderManager();

		$actualHeaders = $sut->applyDefaults($headers, "Access-Control-Allow-Origin: https://default.example");

		self::assertSame($headers, $actualHeaders);
	}

	public function testApplyDefaults_nativeHeadersOverrideDefaultsIgnoringCase():void {
		$sut = new HeaderManager();

		$headers = $sut->applyDefaults([], "Access-Control-Allow-Origin: https://default.example; X-Default: yes", [
			"ACCESS-CONTROL-ALLOW-ORIGIN: https://native.example", "Set-Cookie: session=abc",
		]);

		self::assertSame(["X-Default" => ["yes"]], $headers);
	}

	public function testApplyDefaults_preservesSemicolonsAndColonsInValues():void {
		$sut = new HeaderManager();

		$headers = $sut->applyDefaults([], "Content-Security-Policy: default-src 'none'; img-src https://images.example; report-uri https://report.example:8443/path; X-Default: yes");

		self::assertSame(["default-src 'none'; img-src https://images.example; report-uri https://report.example:8443/path"], $headers["Content-Security-Policy"]);
		self::assertSame(["yes"], $headers["X-Default"]);
	}

	public function testApplyDefaults_preservesQuotedSeparators():void {
		$sut = new HeaderManager();

		$headers = $sut->applyDefaults([], 'X-Text: "keep; next: value"; X-Default: yes');

		self::assertSame(["X-Text" => ['"keep; next: value"'], "X-Default" => ["yes"]], $headers);
	}

	public function testApplyDefaults_ignoresMalformedEntriesAndHeaderInjection():void {
		$sut = new HeaderManager();

		$headers = $sut->applyDefaults([], "invalid; Bad Name: no; X-Bad: one\r\nX-Injected: two; X-Valid: yes");

		self::assertSame(["X-Valid" => ["yes"]], $headers);
	}

	public function testApplyDefaults_lastDuplicateDefaultWins():void {
		$sut = new HeaderManager();

		$headers = $sut->applyDefaults([], "X-Default: first; x-default: last");

		self::assertSame(["x-default" => ["last"]], $headers);
	}

	public function testApplyWithHeader():void {
		$testHeaderArray = [
			"X-PHPGT-TEST" => uniqid(),
			"X-TIMESTAMP" => time(),
		];

		$callbackParameterCalls = [];
		$callback = function($name, $value) use(&$callbackParameterCalls) {
			array_push($callbackParameterCalls, [$name, $value]);
		};

		$responseHeaders = self::createMock(ResponseHeaders::class);
		$responseHeaders->expects(self::once())
			->method("asArray")
			->willReturn($testHeaderArray);

		$sut = new HeaderManager();
		$sut->applyWithHeader($responseHeaders, $callback);

		self::assertCount(count($testHeaderArray), $callbackParameterCalls);
		$index = 0;
		foreach($testHeaderArray as $key => $value) {
			$actualCallbackParameters = $callbackParameterCalls[$index];
			self::assertSame($key, $actualCallbackParameters[0]);
			self::assertSame($value, $actualCallbackParameters[1]);
			$index++;
		}
	}
}
