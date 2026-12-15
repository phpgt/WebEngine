<?php
namespace GT\WebEngine\Test\Integration;

use GT\Config\ConfigFactory;
use GT\Http\Header\RequestHeaders;
use GT\Http\Request;
use GT\Http\Uri;
use GT\Session\Session;
use GT\WebEngine\Dispatch\Dispatcher;
use GT\WebEngine\Init\SessionInit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class ApiSchemaTest extends TestCase {
	#[DataProvider("endpoints")]
	public function testRealRoutingAndLogicUseSiblingSchema(string $uri, string $endpoint):void {
		$this->withEndpoint($uri, $endpoint, function(Dispatcher $dispatcher):void {
			$response = $dispatcher->generateResponse();
			self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
			self::assertSame('{"value":"ok"}', trim((string)$response->getBody()));
			self::assertFileExists("executed");
		});
	}

	public static function endpoints():array {
		return [
			"simple" => ["/endpoint/", "api/endpoint"],
			"index" => ["/endpoint/", "api/endpoint/index"],
			"dynamic" => ["/people/alice/", "api/people/@person"],
			"root index" => ["/", "api/index"],
		];
	}

	public function testInvalidRequestDoesNotRunCommonOrEndpointLogic():void {
		$this->withEndpoint("/endpoint/", "api/endpoint", function(Dispatcher $dispatcher):void {
			$response = $dispatcher->generateResponse();
			self::assertSame(400, $response->getStatusCode());
			self::assertSame("api-schema-request-invalid", json_decode((string)$response->getBody())->code);
			self::assertFileDoesNotExist("executed");
		}, value: "wrong");
	}

	public function testInvalidResponseIsReplacedWithServerError():void {
		$this->withEndpoint("/endpoint/", "api/endpoint", function(Dispatcher $dispatcher):void {
			$response = $dispatcher->generateResponse();
			self::assertSame(500, $response->getStatusCode());
			self::assertSame([
				"error" => "Response does not match API schema.",
				"code" => "api-schema-response-invalid",
			], json_decode((string)$response->getBody(), true));
		}, validResponse: false);
	}

	private function withEndpoint(string $uri, string $endpoint, \Closure $check, string $value = "ok", bool $validResponse = true):void {
		$originalDirectory = getcwd();
		$directory = sys_get_temp_dir() . "/webengine-schema-routing-" . bin2hex(random_bytes(8));
		mkdir("$directory/" . dirname($endpoint), recursive: true);
		$files = [
			"config.ini" => "[app]\nnamespace=SchemaRoutingFixture\n[view]\napi_schema_required=true\n",
			"api/_common.php" => '<?php' . "\n" . 'function go_before():void { file_put_contents("executed", "yes"); }',
			"$endpoint.php" => '<?php' . "\n" . 'use GT\\Json\\Schema\\JSONDocument; function go(JSONDocument $document):void { $document->set("value", "ok"); }',
			"$endpoint.schema.json" => json_encode([
				"\$schema" => "http://json-schema.org/draft-07/schema#",
				"definitions" => [
					"request-post" => ["properties" => ["body" => ["properties" => ["value" => ["const" => "ok"]]]]],
					"response" => ["properties" => ["value" => ["const" => $validResponse ? "ok" : "wrong"]]],
				],
			], JSON_THROW_ON_ERROR),
		];
		foreach($files as $file => $content) {
			file_put_contents("$directory/$file", $content);
		}
		symlink(dirname(__DIR__, 2) . "/vendor", "$directory/vendor");
		$config = ConfigFactory::createForProject($directory, dirname(__DIR__, 2) . "/config.default.ini");
		try {
			chdir($directory);
			$sessionInit = $this->createStub(SessionInit::class);
			$sessionInit->method("getSession")->willReturn($this->createStub(Session::class));
			$dispatcher = new Dispatcher($config, new Request("POST", new Uri("https://example.test$uri"),
				new RequestHeaders(["Accept" => "application/json"])), [
					"_GET" => [], "_POST" => ["value" => $value], "_FILES" => [], "_COOKIE" => [], "_SERVER" => [],
				], static fn() => null, sessionInit: $sessionInit);
			$check($dispatcher);
		}
		finally {
			chdir($originalDirectory);
			unlink("$directory/vendor");
			$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
			foreach($iterator as $file) {
				$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
			}
			rmdir($directory);
		}
	}
}
