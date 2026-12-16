<?php
namespace GT\WebEngine\Test\Logic;

require_once __DIR__ . "/../Fixture/TestAttribute.php";
require_once __DIR__ . "/../Fixture/TestLogHandler.php";

use GT\Logger\LogConfig;
use GT\WebEngine\Test\Fixture\TestLogHandler;

use GT\WebEngine\Logic\LogicExecutor;
use GT\WebEngine\Logic\LogicProjectNamespace;
use GT\WebEngine\Logic\LogicStreamHandler;
use GT\Routing\Assembly;
use GT\ServiceContainer\Injector;
use PHPUnit\Framework\TestCase;

class LogicExecutorTest extends TestCase {
	private string $tmpDir;
	private array $loggerState = [];

	protected function setUp():void {
		parent::setUp();
		foreach(["handlers", "handlerMinLevels", "handlerMaxLevels", "defaultHandlerLevel"] as $name) {
			$property = new \ReflectionProperty(LogConfig::class, $name);
			$this->loggerState[$name] = $property->getValue();
			$property->setValue(null, $name === "defaultHandlerLevel" ? "DEBUG" : []);
		}
		TestLogHandler::$records = [];
		LogConfig::addHandler(new TestLogHandler());
		$this->tmpDir = getcwd() . "/test/phpunit/tmplogic" . uniqid();
		mkdir($this->tmpDir, recursive: true);
		new LogicStreamHandler()->setup();
	}

	protected function tearDown():void {
		$this->deleteDir($this->tmpDir);
		foreach($this->loggerState as $name => $value) {
			(new \ReflectionProperty(LogConfig::class, $name))->setValue(null, $value);
		}
		TestLogHandler::$records = [];
		parent::tearDown();
	}

	public function testInvoke_executesClassMethodFromProjectNamespace():void {
		$relativePath = $this->createLogicFile("ClassPage.php", "<?php\n");
		$projectClassName = (string)(new LogicProjectNamespace($relativePath, "Example\\App"));
		[$projectNamespace, $className] = $this->splitClassName($projectClassName);
		file_put_contents(
			getcwd() . "/" . $relativePath,
			"<?php\nnamespace $projectNamespace;\nclass $className { public function go():void {} }\n",
		);

		$assembly = new Assembly();
		$assembly->add($relativePath);
		$extraArgs = ["flag" => "value"];

		$injector = $this->createMock(Injector::class);
		$injector->expects(self::once())
			->method("invoke")
			->with(
				self::callback(fn(object $instance):bool => $instance::class === $projectClassName),
				"go",
				$extraArgs,
			);

		$sut = new LogicExecutor("Example\\App", $injector);
		$invoked = iterator_to_array($sut->invoke($assembly, "go", $extraArgs), false);

		self::assertSame(["$relativePath::go()"], $invoked);
	}

	public function testLogicProjectNamespace_preservesDynamicMarkers():void {
		self::assertSame(
			"Example\\App\\Page\\Shop\\_Category\\_ItemPage",
			(string)new LogicProjectNamespace(
				"page/shop/@category/@item.php",
				"Example\\App",
			),
		);

		self::assertSame(
			"Example\\App\\Page\\Shop\\_Category\\ItemPage",
			(string)new LogicProjectNamespace(
				"page/shop/@category/item.php",
				"Example\\App",
			),
		);

		self::assertSame(
			"Example\\App\\Page\\Shop\\Category\\ItemPage",
			(string)new LogicProjectNamespace(
				"page/shop/category/item.php",
				"Example\\App",
			),
		);
	}

	public function testInvoke_executesProjectNamespacedFunctionWhenNoClassExists():void {
		$relativePath = $this->createLogicFile("FunctionPage.php", "<?php\n");
		$projectNamespace = (string)(new LogicProjectNamespace($relativePath, "Example\\App"));
		file_put_contents(
			getcwd() . "/" . $relativePath,
			"<?php\nnamespace $projectNamespace;\nfunction go():void {}\n",
		);

		$assembly = new Assembly();
		$assembly->add($relativePath);
		$extraArgs = ["token" => "abc"];
		$expectedFunction = (string)(new LogicProjectNamespace($relativePath, "Example\\App")) . "\\go";

		$injector = $this->createMock(Injector::class);
		$injector->expects(self::once())
			->method("invoke")
			->with(null, $expectedFunction, $extraArgs);

		$sut = new LogicExecutor("Example\\App", $injector);
		$invoked = iterator_to_array($sut->invoke($assembly, "go", $extraArgs), false);

		self::assertSame(["$relativePath::go()"], $invoked);
	}

	public function testInvoke_executesStreamWrappedFunctionAndIncludesAttributeMetadata():void {
		$relativePath = $this->createLogicFile(
			"attribute-demo.php",
			<<<'PHP'
			<?php
			use GT\WebEngine\Test\Fixture\TestAttribute;

			#[TestAttribute("alpha", 123)]
			function go():void {}
			PHP
		);

		$assembly = new Assembly();
		$assembly->add($relativePath);
		$extraArgs = ["payload" => 123];

		$wrappedNamespace = "GT\\AppLogic\\" . str_replace(["/", ".", "-", "@", "+", "~", "%"], ["\\", "_", "_", "_", "_", "_", "_"], $relativePath);
		$expectedFunction = $wrappedNamespace . "\\go";

		$injector = $this->createMock(Injector::class);
		$injector->expects(self::once())
			->method("invoke")
			->with(null, $expectedFunction, $extraArgs);

		$sut = new LogicExecutor("Example\\App", $injector);
		$invoked = iterator_to_array($sut->invoke($assembly, "go", $extraArgs), false);

		self::assertSame([
			$relativePath . '::go()#GT\WebEngine\Test\Fixture\TestAttribute("alpha",123)',
		], $invoked);
	}

	public function testInvoke_skipsMissingHandlersWithoutCallingInjector():void {
		$relativePath = $this->createLogicFile(
			"missing.php",
			<<<'PHP'
			<?php
			function different_function():void {}
			PHP
		);

		$assembly = new Assembly();
		$assembly->add($relativePath);

		$injector = $this->createMock(Injector::class);
		$injector->expects(self::never())
			->method("invoke");

		$sut = new LogicExecutor("Example\\App", $injector);
		$invoked = iterator_to_array($sut->invoke($assembly, "go"), false);

		self::assertSame([], $invoked);
	}

	public function testHandlerMethodRestrictions():void {
		$cases = [
			["", ["POST"], ["GET", "POST", "PUT", "DELETE", "HEAD"]],
			['#[AllowGetMethod]', ["GET", "POST"], ["GET", "POST"]],
			['#[AllowMethod("GET", "POST")]', ["GET", "POST"], ["GET", "POST"]],
			['#[AllowMethod("put")]', ["PUT"], ["PUT"]],
			['#[AllowMethod]', [], []],
			['#[BlockMethod("get", "HEAD")]', ["POST"], ["POST", "PUT", "DELETE"]],
			['#[BlockMethod("POST")]', [], ["GET", "PUT", "DELETE", "HEAD"]],
			['#[AllowMethod("GET", "POST"), BlockMethod("GET")]', ["POST"], ["POST"]],
			['#[AllowGetMethod, BlockMethod("POST")]', ["GET"], ["GET"]],
		];
		foreach(["function", "class", "wrapped"] as $style) {
			foreach(["go", "go_before", "go_after", "do_save"] as $name) {
				foreach($cases as [$attribute, $doMethods, $goMethods]) {
					foreach(["GET", "POST", "PUT", "DELETE", "HEAD"] as $method) {
						$relativePath = $this->createLogicFile(uniqid("action") . ".php", "<?php\n");
						$namespace = (string)new LogicProjectNamespace($relativePath, "Example\\App");
						$handler = "$attribute function $name():void {}";
						if($style === "class") {
							[$namespace, $className] = $this->splitClassName($namespace);
							$handler = "class $className { $attribute public function $name():void {} }";
						}
						$declaration = $style === "wrapped" ? "" : "namespace $namespace;\n";
						$imports = "use GT\\WebEngine\\Logic\\{AllowMethod, BlockMethod, AllowGetMethod};\n";
						file_put_contents(getcwd() . "/" . $relativePath, "<?php\n$declaration$imports$handler\n");
						$assembly = new Assembly();
						$assembly->add($relativePath);
						$expected = in_array($method, $name === "do_save" ? $doMethods : $goMethods, true);
						$injector = $this->createMock(Injector::class);
						$injector->expects(self::exactly($expected ? 1 : 0))->method("invoke");
						$sut = new LogicExecutor("Example\\App", $injector, requestMethod: $method);
						TestLogHandler::$records = [];
						$invoked = iterator_to_array($sut->invoke($assembly, $name), false);
						$shouldWarn = !$expected && $name === "do_save";
						self::assertCount($shouldWarn ? 1 : 0, TestLogHandler::$records);
						if($shouldWarn) {
							$record = TestLogHandler::$records[0];
							self::assertSame("WARNING", $record["level"]);
							self::assertSame($method, $record["context"]["method"]);
							self::assertSame($doMethods, $record["context"]["allowed_methods"]);
							self::assertStringContainsString($name, $record["context"]["handler"]);
							self::assertStringEndsWith($relativePath, $record["context"]["file"]);
						}
						self::assertCount($expected ? 1 : 0, $invoked, "$style $name $method $attribute");
					}
				}
			}
		}
	}

	private function createLogicFile(string $name, string $contents):string {
		$file = $this->tmpDir . "/" . $name;
		file_put_contents($file, $contents);
		return ltrim(substr($file, strlen(getcwd())), "/");
	}

	private function deleteDir(string $dir):void {
		if(!is_dir($dir)) {
			return;
		}

		foreach(scandir($dir) ?: [] as $item) {
			if($item === "." || $item === "..") {
				continue;
			}

			$path = $dir . "/" . $item;
			if(is_dir($path)) {
				$this->deleteDir($path);
			}
			else {
				unlink($path);
			}
		}

		rmdir($dir);
	}

	/** @return array{0:string,1:string} */
	private function splitClassName(string $fqcn):array {
		$pos = strrpos($fqcn, "\\");
		return [
			substr($fqcn, 0, $pos),
			substr($fqcn, $pos + 1),
		];
	}
}
