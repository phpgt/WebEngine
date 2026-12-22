<?php
namespace GT\WebEngine\Test\Dispatch;

use GT\Http\Header\RequestHeaders;
use GT\Http\Header\ResponseHeaders;
use GT\Http\Request;
use GT\Http\Uri;
use GT\WebEngine\Dispatch\CorsPreflight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CorsPreflightTest extends TestCase {
	#[DataProvider("preflightRequests")]
	public function testCreateResponse_enforcesConfiguredPolicy(array $policy, array $requestHeaders, int $expectedStatus):void {
		$headers = new ResponseHeaders(array_replace([
			"Access-Control-Allow-Origin" => "https://api.horse",
			"Access-Control-Allow-Methods" => "GET, POST, OPTIONS",
			"Access-Control-Allow-Headers" => "Authorization, Content-Type",
		], $policy));
		$request = new Request("OPTIONS", new Uri("http://localhost:7777/info"), new RequestHeaders(array_replace([
			"Origin" => "https://api.horse",
			"Access-Control-Request-Method" => "GET",
			"Access-Control-Request-Headers" => "authorization",
		], $requestHeaders)));
		$sut = new CorsPreflight($headers);

		$response = $sut->createResponse($request);

		self::assertNotNull($response);
		self::assertSame($expectedStatus, $response->getStatusCode());
		self::assertSame("", (string)$response->getBody());
		self::assertFalse($response->hasHeader("Location"));
		self::assertSame($headers->get("Access-Control-Allow-Origin")->getValue(), $response->getHeaderLine("Access-Control-Allow-Origin"));
		self::assertSame("Origin, Access-Control-Request-Method, Access-Control-Request-Headers", $response->getHeaderLine("Vary"));
	}

	public static function preflightRequests():array {
		return [
			"allowed" => [[], [], 204],
			"multiple requested headers" => [[], ["Access-Control-Request-Headers" => "AUTHORIZATION, content-type"], 204],
			"no requested headers" => [[], ["Access-Control-Request-Headers" => ""], 204],
			"allowed POST" => [[], ["Access-Control-Request-Method" => "POST"], 204],
			"wrong origin" => [[], ["Origin" => "https://other.example"], 403],
			"empty origin" => [[], ["Origin" => ""], 403],
			"empty requested method" => [[], ["Access-Control-Request-Method" => ""], 403],
			"disallowed method" => [[], ["Access-Control-Request-Method" => "DELETE"], 403],
			"disallowed header" => [[], ["Access-Control-Request-Headers" => "authorization, x-unknown"], 403],
			"method names are case sensitive" => [[], ["Access-Control-Request-Method" => "get"], 403],
			"origin not configured" => [["Access-Control-Allow-Origin" => ""], [], 403],
			"methods not configured" => [["Access-Control-Allow-Methods" => ""], [], 403],
			"headers not configured" => [["Access-Control-Allow-Headers" => ""], [], 403],
			"explicit method list required" => [["Access-Control-Allow-Methods" => "*"], [], 403],
			"Authorization must be explicit" => [["Access-Control-Allow-Headers" => "*"], [], 403],
			"wildcard origin" => [["Access-Control-Allow-Origin" => "*"], [], 204],
			"wildcard origin with credentials" => [["Access-Control-Allow-Origin" => "*", "Access-Control-Allow-Credentials" => "true"], [], 403],
			"explicit origin with credentials" => [["Access-Control-Allow-Credentials" => "true"], [], 204],
		];
	}

	#[DataProvider("ordinaryRequests")]
	public function testCreateResponse_leavesOrdinaryRequestsAlone(string $method, array $headers):void {
		$request = new Request($method, new Uri("http://localhost/info/"), new RequestHeaders($headers));
		$sut = new CorsPreflight(new ResponseHeaders());

		$response = $sut->createResponse($request);

		self::assertNull($response);
	}

	public static function ordinaryRequests():array {
		return [
			"GET" => ["GET", ["Origin" => "https://api.horse", "Access-Control-Request-Method" => "GET"]],
			"plain OPTIONS" => ["OPTIONS", []],
			"OPTIONS without requested method" => ["OPTIONS", ["Origin" => "https://api.horse"]],
			"OPTIONS without origin" => ["OPTIONS", ["Access-Control-Request-Method" => "GET"]],
		];
	}

	public function testCreateResponse_preservesConfiguredVaryAndPolicy():void {
		$headers = new ResponseHeaders([
			"Access-Control-Allow-Origin" => "https://api.horse",
			"Access-Control-Allow-Methods" => "GET",
			"Vary" => "Accept-Encoding, origin",
		]);
		$request = new Request("OPTIONS", new Uri("http://localhost/info/"), new RequestHeaders([
			"Origin" => "https://api.horse",
			"Access-Control-Request-Method" => "GET",
		]));
		$sut = new CorsPreflight($headers);

		$response = $sut->createResponse($request);

		self::assertSame(204, $response->getStatusCode());
		self::assertSame("Accept-Encoding, origin, Access-Control-Request-Method, Access-Control-Request-Headers", $response->getHeaderLine("Vary"));
		self::assertSame("Accept-Encoding, origin", $headers->get("Vary")->getValue());
	}
}
