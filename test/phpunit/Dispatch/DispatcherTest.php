<?php
namespace GT\WebEngine\Test\Dispatch;

use Exception;
use GT\Config\Config;
use GT\Dom\Element;
use GT\Dom\HTMLDocument;
use GT\DomTemplate\BindableCache;
use GT\DomTemplate\Binder;
use GT\DomTemplate\DocumentBinder;
use GT\DomTemplate\ElementBinder;
use GT\DomTemplate\HTMLAttributeBinder;
use GT\DomTemplate\HTMLAttributeCollection;
use GT\DomTemplate\ListBinder;
use GT\DomTemplate\ListElementCollection;
use GT\DomTemplate\PlaceholderBinder;
use GT\DomTemplate\TableBinder;
use GT\Http\Request;
use GT\Http\Response;
use GT\Http\ResponseStatusException\ClientError\HttpNotFound;
use GT\Http\ResponseStatusException\Redirection\HttpNotModified;
use GT\Http\ResponseStatusException\ResponseStatusException;
use GT\Http\ServerInfo;
use GT\Http\StatusCode;
use GT\Http\Stream;
use GT\Http\Uri;
use GT\Input\Input;
use GT\Json\Schema\JSONDocument;
use GT\Logger\LogConfig;
use GT\Routing\Assembly;
use GT\Routing\BaseRouter;
use GT\Routing\Path\DynamicPath;
use GT\Session\Session;
use GT\ServiceContainer\ServiceNotFoundException;
use GT\WebEngine\Dispatch\Dispatcher;
use GT\WebEngine\Dispatch\ErrorPageNotFoundException;
use GT\WebEngine\Dispatch\HeaderManager;
use GT\WebEngine\Init\RequestInit;
use GT\WebEngine\Init\RouterInit;
use GT\WebEngine\Init\SessionInit;
use GT\WebEngine\Init\ViewModelInit;
use GT\WebEngine\Logic\AppAutoloader;
use GT\WebEngine\Logic\LogicAssemblyComponentList;
use GT\WebEngine\Logic\LogicExecutor;
use GT\WebEngine\Logic\LogicStreamHandler;
use GT\WebEngine\Logic\ViewModelProcessor;
use GT\WebEngine\Test\Fixture\TestLogHandler;
use GT\WebEngine\View\HTMLView;
use GT\WebEngine\View\JSONView;
use GT\WebEngine\View\NullView;
use GT\WebEngine\View\ViewStreamer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class DispatcherTest extends TestCase {
	protected function setUp():void {
		parent::setUp();
		$this->resetLoggerState();
		LogConfig::addHandler(new TestLogHandler());
	}

	protected function tearDown():void {
		$this->removeRoutingFixture();

		foreach($this->apiSchemaFiles as $file) {
			unlink($file);
		}
		foreach($this->apiSchemaDirectories as $directory) {
			rmdir($directory);
		}
		$this->resetLoggerState();
		parent::tearDown();
	}

	public function testGenerateResponse_returnsPreparedRedirectResponse():void {
		$appAutoloader = $this->createMock(AppAutoloader::class);
		$appAutoloader->expects(self::once())
			->method("setup");
		$logicStreamHandler = $this->createMock(LogicStreamHandler::class);
		$logicStreamHandler->expects(self::once())
			->method("setup");

		$finishedResponse = null;
		$sut = new Dispatcher(
			$this->createConfig(),
			$this->createRequest("/redirect-me"),
			$this->createGlobals(),
			function(Response $response)use(&$finishedResponse):void {
				$finishedResponse = $response;
			},
			null,
			$appAutoloader,
			$logicStreamHandler,
		);

		$response = $sut->generateResponse();

		self::assertSame(StatusCode::PERMANENT_REDIRECT, $response->getStatusCode());
		self::assertSame("https://example.test/redirect-me/", $response->getHeaderLine("Location"));
		self::assertSame($response, $finishedResponse);
		self::assertNull($sut->getSessionInit());
	}

	public function testGenerateResponse_throwsNotFoundWhenNoDistinctFilesExist():void {
		$sut = $this->createDispatcher();

		$this->expectException(HttpNotFound::class);

		try {
			$sut->generateResponse();
		}
		finally {
			$response = $this->getPrivateProperty($sut, "response");
			self::assertSame(StatusCode::NOT_FOUND, $response->getStatusCode());
		}
	}

	public function testGenerateResponse_processesResponseAndDefaultsStatusToOk():void {
		$viewModel = new HTMLDocument("<!doctype html><body><main data-bind>Content</main></body>");
		$view = new HTMLView(new Stream());
		$viewAssembly = $this->createAssembly("/tmp/page.html");
		$logicAssembly = new Assembly();

		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->expects(self::once())
			->method("processDynamicPath")
			->with(
				self::identicalTo($viewModel),
				self::isInstanceOf(DynamicPath::class),
			);
		$processor->expects(self::once())
			->method("processPartialContent")
			->with(self::identicalTo($viewModel))
			->willReturn(new LogicAssemblyComponentList());

		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())
			->method("stream")
			->with(
				self::identicalTo($view),
				self::identicalTo($viewModel),
			);

		$sut = $this->createDispatcher(
			input: new Input([], [], []),
			view: $view,
			viewModel: $viewModel,
			viewAssembly: $viewAssembly,
			logicAssembly: $logicAssembly,
			viewModelProcessor: $processor,
			viewStreamer: $viewStreamer,
		);

		$response = $sut->generateResponse();

		self::assertSame(StatusCode::OK, $response->getStatusCode());
		self::assertSame($this->getPrivateProperty($sut, "sessionInit"), $sut->getSessionInit());
	}

	public function testGenerateResponse_streamsJsonDocumentMutatedByPostLogic():void {
		$stream = new Stream();
		$view = new JSONView($stream);
		$viewModel = new JSONDocument();
		$logicAssembly = $this->createAssembly("/tmp/api.php");

		$viewModelInit = $this->createMock(ViewModelInit::class);
		$viewModelInit->expects(self::once())
			->method("getViewModelProcessor")
			->willReturn(null);
		$viewModelInit->expects(self::never())
			->method("initHTMLDocument");

		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use($logicAssembly, $viewModel):\Generator {
				self::assertSame($logicAssembly, $assembly);
				if($name !== "go") {
					return;
				}

				$viewModel->set("hello", "Greg");
				yield "/tmp/api.php::go()";
			});

		$sut = $this->createDispatcher(
			request: $this->createRequest("/hello", "POST"),
			view: $view,
			viewModel: $viewModel,
			logicAssembly: $logicAssembly,
			viewModelInit: $viewModelInit,
			logicExecutor: $logicExecutor,
			viewStreamer: new ViewStreamer(),
		);

		$response = $sut->generateResponse();

		self::assertSame(StatusCode::OK, $response->getStatusCode());
		self::assertSame("application/json", $response->getHeaderLine("Content-Type"));
		self::assertSame("{\"hello\":\"Greg\"}\n", (string)$stream);
		self::assertSame("/tmp/api:go", $response->getHeaderLine("X-Logic-Execution"));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("jsonErrorProvider")]
	public function testGenerateResponse_jsonDocumentErrorFinishesResponseAndInterruptsLogic(
		?array $context,
		?int $existingStatus,
		string $expectedJson,
		?int $errorStatus = StatusCode::UNPROCESSABLE_ENTITY,
	):void {
		$stream = new Stream();
		$view = new JSONView($stream);
		$viewModel = new JSONDocument();
		$logicAssembly = $this->createAssembly("/tmp/api.php");
		$finishedResponse = null;

		$viewModelInit = $this->createMock(ViewModelInit::class);
		$viewModelInit->method("getViewModelProcessor")
			->willReturn(null);

		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use($logicAssembly, $viewModel, $context, $errorStatus):\Generator {
				self::assertSame($logicAssembly, $assembly);
				if($name !== "go") {
					return;
				}

				if($errorStatus === null) {
					$viewModel->error("missing parameter: name");
				}
				else {
					$viewModel->error("missing parameter: name", $errorStatus, $context);
				}
				$viewModel->set("hello", "Greg");
				yield "/tmp/api.php::go()";
			});

		$sut = $this->createDispatcher(
			request: $this->createRequest("/hello", "POST"),
			view: $view,
			viewModel: $viewModel,
			logicAssembly: $logicAssembly,
			viewModelInit: $viewModelInit,
			logicExecutor: $logicExecutor,
			viewStreamer: new ViewStreamer(),
			finishCallback: function(Response $response)use(&$finishedResponse):void {
				$finishedResponse = $response;
			},
		);

		if($existingStatus !== null) {
			$this->setPrivateProperty($sut, "response", new Response($existingStatus));
		}
		$response = $sut->generateResponse();

		self::assertSame($existingStatus ?? $errorStatus ?? StatusCode::BAD_REQUEST, $response->getStatusCode());
		self::assertSame("application/json", $response->getHeaderLine("Content-Type"));
		self::assertSame($expectedJson . "\n", (string)$stream);
		self::assertSame($response, $finishedResponse);
		self::assertSame("", $response->getHeaderLine("X-Logic-Execution"));
	}

	public static function jsonErrorProvider():array {
		return [
			"default status" => [null, null, '{"error":"missing parameter: name"}', null],
			"no context" => [null, null, '{"error":"missing parameter: name"}'],
			"context" => [["field" => "name"], null, '{"error":"missing parameter: name","errorContext":{"field":"name"}}'],
			"existing status" => [null, StatusCode::BAD_REQUEST, '{"error":"missing parameter: name"}'],
		];
	}

	public function testGenerateResponse_executesComponentAndPageLogicAndAppliesHeaders():void {
		$viewModel = new HTMLDocument(
			'<!doctype html><body>'
			. '<widget-one data-element="widget-one"></widget-one>'
			. '<main data-bind>Content</main>'
			. '</body>'
		);
		$component = $viewModel->querySelector("widget-one");
		self::assertInstanceOf(Element::class, $component);

		$componentAssembly = $this->createAssembly("/tmp/component.php");
		$componentList = new LogicAssemblyComponentList();
		$componentList->addAssemblyComponent($componentAssembly, $component);

		$view = new HTMLView(new Stream());
		$viewAssembly = $this->createAssembly("/tmp/page.html");
		$logicAssembly = $this->createAssembly("/tmp/page.php");

		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn($componentList);

		$viewModelInit = $this->createViewModelInit($processor, true);

		$invocations = [];
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name, array $extraArgs)use(&$invocations, $componentAssembly, $logicAssembly, $component):\Generator {
				$invocations[] = [
					"assembly" => $assembly === $componentAssembly ? "component" : "page",
					"name" => $name,
					"extraArgs" => $extraArgs,
				];
				yield ($assembly === $componentAssembly ? "/tmp/component.php" : "/tmp/page.php") . "::$name()";
			});

		$headerManager = $this->createMock(HeaderManager::class);
		$headerManager->expects(self::once())
			->method("applyWithHeader")
			->willReturnCallback(function($responseHeaders, $withHeader):Response {
				return $withHeader("X-Test", "applied");
			});

		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())
			->method("stream")
			->with(
				self::identicalTo($view),
				self::identicalTo($viewModel),
			);

		$sut = $this->createDispatcher(
			input: new Input(["do" => "save-item"], [], []),
			view: $view,
			viewModel: $viewModel,
			viewAssembly: $viewAssembly,
			logicAssembly: $logicAssembly,
			viewModelInit: $viewModelInit,
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
			headerManager: $headerManager,
		);

		$response = $sut->generateResponse();

		self::assertSame(StatusCode::OK, $response->getStatusCode());
		self::assertSame("applied", $response->getHeaderLine("X-Test"));
		self::assertSame(
			"/tmp/component:go_before;"
			. "/tmp/component:do_save_item;"
			. "/tmp/component:go;"
			. "/tmp/component:go_after;"
			. "/tmp/page:go_before;"
			. "/tmp/page:do_save_item;"
			. "/tmp/page:go;"
			. "/tmp/page:go_after",
			$response->getHeaderLine("X-Logic-Execution"),
		);
		self::assertSame([
			["assembly" => "component", "name" => "go_before"],
			["assembly" => "component", "name" => "do_save_item"],
			["assembly" => "component", "name" => "go"],
			["assembly" => "component", "name" => "go_after"],
			["assembly" => "page", "name" => "go_before"],
			["assembly" => "page", "name" => "do_save_item"],
			["assembly" => "page", "name" => "go"],
			["assembly" => "page", "name" => "go_after"],
		], array_map(fn(array $item):array => [
			"assembly" => $item["assembly"],
			"name" => $item["name"],
		], $invocations));

		$componentArgs = $invocations[0]["extraArgs"];
		self::assertArrayHasKey(Binder::class, $componentArgs);
		self::assertArrayHasKey(Element::class, $componentArgs);
		self::assertArrayHasKey("GT\\DomTemplate\\Binder", $componentArgs);
		self::assertArrayHasKey("GT\\Dom\\Element", $componentArgs);
		self::assertSame($component, $componentArgs[Element::class]);
		self::assertSame([], $invocations[4]["extraArgs"]);
	}

	public function testGenerateResponse_componentFormDoActionDoesNotRunPageDoAction():void {
		$html = <<<HTML
		<!doctype html>
		<body>
			<form method="post"><button name="do" value="save-item">Save</button></form>
		<widget-one>
			<form method="post">
				<input type="hidden" name="__component" value="widget-one">
				<button name="do" value="save-item">Save</button>
			</form>
		</widget-one>
		</body>
		HTML;

		$viewModel = new HTMLDocument($html);
		$component = $viewModel->querySelector("widget-one");
		self::assertInstanceOf(Element::class, $component);

		$componentAssembly = $this->createAssembly("/tmp/component.php");
		$componentList = new LogicAssemblyComponentList();
		$componentList->addAssemblyComponent($componentAssembly, $component);

		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn($componentList);

		$invocations = [];
		$logicAssembly = $this->createAssembly("/tmp/page.php");
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use(&$invocations, $componentAssembly):\Generator {
				$invocations[] = [
					"assembly" => $assembly === $componentAssembly ? "component" : "page",
					"name" => $name,
				];
				yield ($assembly === $componentAssembly ? "/tmp/component.php" : "/tmp/page.php") . "::$name()";
			});

		$sut = $this->createDispatcher(
			input: new Input([], [
				"__component" => "widget-one",
				"do" => "save-item",
			]),
			viewModel: $viewModel,
			logicAssembly: $logicAssembly,
			viewModelInit: $this->createViewModelInit($processor, true),
			logicExecutor: $logicExecutor,
		);

		$response = $sut->generateResponse();

		self::assertSame(StatusCode::OK, $response->getStatusCode());
		self::assertSame([
			["assembly" => "component", "name" => "go_before"],
			["assembly" => "component", "name" => "do_save_item"],
			["assembly" => "component", "name" => "go"],
			["assembly" => "component", "name" => "go_after"],
			["assembly" => "page", "name" => "go_before"],
			["assembly" => "page", "name" => "go"],
			["assembly" => "page", "name" => "go_after"],
		], $invocations);
	}

	public function testProcessResponse_rethrowsComponentThrowableOutsideErrorMode():void {
		$viewModel = new HTMLDocument('<!doctype html><body><widget-one data-element="widget-one"></widget-one></body>');
		$component = $viewModel->querySelector("widget-one");
		self::assertInstanceOf(Element::class, $component);

		$componentList = new LogicAssemblyComponentList();
		$componentList->addAssemblyComponent($this->createAssembly("/tmp/component.php"), $component);

		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn($componentList);

		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willThrowException(new Exception("component failed"));

		$sut = $this->createDispatcher(
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			viewModelProcessor: $processor,
			logicExecutor: $logicExecutor,
		);

		$this->expectExceptionMessage("component failed");
		$sut->processResponse();
	}

	public function testProcessResponse_rethrowsPageThrowableOutsideErrorMode():void {
		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn(new LogicAssemblyComponentList());

		$pageAssembly = $this->createAssembly("/tmp/page.php");
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly):\Generator {
				if($assembly->current() === "/tmp/page.php") {
					throw new Exception("page failed");
				}
				if(false) {
					yield "";
				}
			});

		$sut = $this->createDispatcher(
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			logicAssembly: $pageAssembly,
			viewModelProcessor: $processor,
			logicExecutor: $logicExecutor,
		);

		$this->expectExceptionMessage("page failed");
		$sut->processResponse();
	}

	public function testGenerateResponse_stopsProcessingAfterRedirectFromLogic():void {
		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn(new LogicAssemblyComponentList());

		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::never())
			->method("stream");

		$invocations = [];
		$response = null;
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use(&$invocations, &$response):\Generator {
				$invocations[] = [$assembly->current(), $name];
				if($assembly->current() === "/tmp/page.php" && $name === "go") {
					$response->redirect("./?new-state");
				}
				if(false) {
					yield "";
				}
			});

		$sut = $this->createDispatcher(
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			viewModelProcessor: $processor,
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
		);
		$response = $this->getPrivateProperty($sut, "response");
		self::assertInstanceOf(Response::class, $response);

		$generatedResponse = $sut->generateResponse();

		self::assertSame(StatusCode::SEE_OTHER, $generatedResponse->getStatusCode());
		self::assertSame("./?new-state", $generatedResponse->getHeaderLine("Location"));
		self::assertSame([
			["/tmp/page.php", "go_before"],
			["/tmp/page.php", "go"],
		], $invocations);
	}

	public function testProcessResponse_swallowsThrowablesDuringErrorModeAndBindsTrace():void {
		$viewModel = new HTMLDocument(
			'<!doctype html><body>'
			. '<widget-one data-element="widget-one"></widget-one>'
			. '<div data-bind:text></div>'
			. '<pre data-bind:text="trace"></pre>'
			. '</body>'
		);
		$component = $viewModel->querySelector("widget-one");
		self::assertInstanceOf(Element::class, $component);

		$componentAssembly = $this->createAssembly("/tmp/component.php");
		$logicAssembly = $this->createAssembly("/tmp/page.php");
		$componentList = new LogicAssemblyComponentList();
		$componentList->addAssemblyComponent($componentAssembly, $component);

		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn($componentList);

		$viewModelInit = $this->createViewModelInit($processor, true);

		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly):\Generator {
				if($assembly->current() === "/tmp/component.php") {
					throw new Exception("component boom");
				}
				throw new Exception("page boom");
			});

		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())
			->method("stream");

		$throwable = $this->createExceptionWithTrace(
			"render failed",
			getcwd() . "/src/Page/go.php",
			123,
			[
			[
				"class" => "Example\\Handler",
				"function" => "go",
				"file" => getcwd() . "/src/Page/go.php",
				"line" => 55,
			],
			[
				"file" => "gt-logic-stream:///tmp/page.php",
				"line" => 99,
			],
			[
				"file" => getcwd() . "/src/Page/ignored.php",
				"line" => 999,
			],
		]);

		$sut = $this->createDispatcher(
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			logicAssembly: $logicAssembly,
			viewModelInit: $viewModelInit,
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
		);

		$sut->processResponse($throwable);

		$rendered = (string)$viewModel;
		self::assertStringContainsString("render failed", $rendered);
		self::assertStringContainsString('#0 Exception("render failed")', $rendered);
		self::assertStringContainsString('src/Page/go.php(123)', $rendered);
		self::assertStringContainsString('gt-logic-stream:///tmp/page.php(99)', $rendered);
		self::assertStringNotContainsString('ignored.php', $rendered);
	}

	public function testGenerateErrorResponse_throwsWhenNoErrorViewExists():void {
		$this->resetLoggerState();
		LogConfig::addHandler(new TestLogHandler());
		$sut = $this->createDispatcher();
		$throwable = $this->createResponseStatusException(418);

		try {
			$sut->generateErrorResponse($throwable);
			self::fail("Expected missing error view to throw.");
		}
		catch(ErrorPageNotFoundException $exception) {
			self::assertSame(418, $exception->getCode());
		}

		self::assertCount(1, TestLogHandler::$records);
		self::assertSame("WARNING", TestLogHandler::$records[0]["level"]);
		self::assertSame("Error page template not found for HTTP 418", TestLogHandler::$records[0]["message"]);
		self::assertSame("/page/", TestLogHandler::$records[0]["context"]["uri"]);
	}

	public function testGenerateErrorResponse_returnsNotModifiedWithoutErrorView():void {
		$this->resetLoggerState();
		LogConfig::addHandler(new TestLogHandler());
		$sut = $this->createDispatcher();

		$response = $sut->generateErrorResponse(new HttpNotModified());

		self::assertSame(StatusCode::NOT_MODIFIED, $response->getStatusCode());
		self::assertCount(0, TestLogHandler::$records);
	}

	public function testGenerateErrorResponse_usesThrowableStatusAndReturnsResponse():void {
		$viewModel = new HTMLDocument('<!doctype html><body><div data-bind:text></div><pre data-bind:text="trace"></pre></body>');
		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn(new LogicAssemblyComponentList());
		$viewModelInit = $this->createViewModelInit($processor, true);

		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())
			->method("stream");

		$throwable = $this->createResponseStatusException(
			418,
			"teapot",
			getcwd() . "/src/Error.php",
			88,
			[],
		);

		$sut = $this->createDispatcher(
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/error.html"),
			logicAssembly: new Assembly(),
			viewModelInit: $viewModelInit,
			viewStreamer: $viewStreamer,
		);

		$response = $sut->generateErrorResponse($throwable);

		self::assertSame(418, $response->getStatusCode());
		self::assertStringContainsString("teapot", (string)$viewModel);
	}

	public function testGenerateErrorResponse_doesNotVerifyCsrfTokenAgainForPostRequest():void {
		$token = "CSRF_spent-token";
		$sessionState = [
			"tokenList" => [$token => time()],
		];
		$viewModel = new HTMLDocument('<!doctype html><body><h1 data-bind:text></h1></body>');
		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processDynamicPath");
		$processor->method("processPartialContent")
			->willReturn(new LogicAssemblyComponentList());
		$viewModelInit = $this->createViewModelInit($processor, true);

		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())
			->method("stream");

		$sut = $this->createDispatcher(
			request: $this->createRequest("/page/", "POST"),
			globals: $this->createGlobals(post: ["csrf-token" => $token]),
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/error.html"),
			logicAssembly: new Assembly(),
			viewModelInit: $viewModelInit,
			viewStreamer: $viewStreamer,
			sessionInit: $this->createSessionInitWithState($sessionState),
		);

		$response = $sut->generateErrorResponse(new Exception("post failed"));

		self::assertSame(StatusCode::INTERNAL_SERVER_ERROR, $response->getStatusCode());
		self::assertStringContainsString("post failed", (string)$viewModel);
	}

	public function testGenerateBasicErrorResponse_missingImportHasFriendlyContext():void {
		$sut = $this->createDispatcher();
		$throwable = new ServiceNotFoundException('GT\\AppLogic\\page\\index_php\\AnotherThing');
		$this->setExceptionProperty($throwable, "trace", []);
		$response = $sut->generateBasicErrorResponse($throwable, new ErrorPageNotFoundException());
		$document = new HTMLDocument((string)$response->getBody());

		self::assertSame(500, $response->getStatusCode());
		self::assertStringContainsString("AnotherThing could not be found", $document->textContent);
		self::assertStringContainsString("use statement", $document->textContent);
		self::assertSame(
			"https://www.php.gt/docs/WebEngine/Class-imports-in-page-logic/",
			$document->querySelector("a")->getAttribute("href"),
		);
		self::assertStringContainsString($throwable->getMessage(), $document->textContent);
		self::assertStringContainsString($throwable->getFile(), $document->textContent);
	}

	public function testGenerateBasicErrorResponse_escapesFriendlyContext():void {
		$sut = $this->createDispatcher();
		$throwable = new ServiceNotFoundException('GT\\AppLogic\\page\\index_php\\<strong>AnotherThing</strong>');
		$this->setExceptionProperty($throwable, "trace", []);
		$response = $sut->generateBasicErrorResponse($throwable, new ErrorPageNotFoundException());
		$document = new HTMLDocument((string)$response->getBody());

		self::assertNull($document->querySelector("strong"));
		self::assertStringContainsString("<strong>AnotherThing</strong> could not be found", $document->textContent);
		self::assertStringContainsString($throwable->getMessage(), $document->textContent);
	}

	#[DataProvider("errorContextResponseModes")]
	public function testGenerateBasicErrorResponse_missingImportContextIsDevelopmentOnly(bool $production, bool $json):void {
		$sut = $this->createDispatcher(
			production: $production,
			view: $json ? new JSONView(new Stream()) : new HTMLView(new Stream()),
			viewModel: $json ? new JSONDocument() : new HTMLDocument(),
		);
		$throwable = new ServiceNotFoundException('GT\\AppLogic\\page\\_common_php\\AnotherThing');
		$this->setExceptionProperty($throwable, "trace", []);
		$response = $sut->generateBasicErrorResponse($throwable, new ErrorPageNotFoundException());

		if(!$json) {
			self::assertSame(!$production, str_contains((string)$response->getBody(), "use statement"));
			return;
		}

		$error = json_decode((string)$response->getBody(), true);
		self::assertSame($throwable->getMessage(), $error["error"]);
		self::assertSame(get_class($throwable), $error["type"]);
		self::assertSame(!$production, isset($error["context"]));
		if(!$production) {
			self::assertStringContainsString("AnotherThing could not be found", $error["context"]["message"]);
			self::assertStringContainsString("use statement", $error["context"]["suggestion"]);
			self::assertSame(
				"https://www.php.gt/docs/WebEngine/Class-imports-in-page-logic/",
				$error["context"]["documentationUrl"],
			);
		}
	}

	public static function errorContextResponseModes():iterable {
		yield "development HTML" => [false, false];
		yield "production HTML" => [true, false];
		yield "development JSON" => [false, true];
		yield "production JSON" => [true, true];
	}

	#[DataProvider("errorContextVisibility")]
	public function testGenerateErrorResponse_bindsFriendlyContextInDevelopmentOnly(bool $production):void {
		$viewModel = new HTMLDocument('<body><p id="original" data-bind:text></p>'
			. '<section data-element="errorContext"><p data-bind:text="errorContext"></p>'
			. '<p data-bind:text="errorSuggestion"></p><a data-bind:href="errorDocumentationUrl">Docs</a></section></body>');
		$sut = $this->createDispatcher(
			production: $production,
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/error.html"),
			viewModelInit: $this->createViewModelInit($this->createStub(ViewModelProcessor::class), true),
		);
		$throwable = new ServiceNotFoundException('GT\\AppLogic\\page\\index_php\\AnotherThing');
		$sut->generateErrorResponse($throwable);

		self::assertSame($throwable->getMessage(), $viewModel->querySelector("#original")->textContent);
		self::assertSame(!$production, str_contains($viewModel->textContent, "use statement"));
		if(!$production) {
			self::assertSame(
				"https://www.php.gt/docs/WebEngine/Class-imports-in-page-logic/",
				$viewModel->querySelector("a")->getAttribute("href"),
			);
		}
	}

	public static function errorContextVisibility():iterable {
		yield "development" => [false];
		yield "production" => [true];
	}

	public function testGenerateBasicErrorResponse_forNotFoundIncludesHelpfulDevelopmentDetail():void {
		$sut = $this->createDispatcher(production: false);
		$this->setResponseStatus($sut, 404);

		$response = $sut->generateBasicErrorResponse(
			new HttpNotFound(),
			new Exception("inner"),
		);

		$body = (string)$response->getBody();
		self::assertSame(404, $response->getStatusCode());
		self::assertStringContainsString("The server could not find the requested resource.", $body);
		self::assertStringContainsString("<p style=\"white-space: pre\">Additionally", $body);
		self::assertStringContainsString("/error-pages/404.html", $body);
	}

	public function testGenerateBasicErrorResponse_forNotFoundOmitsMissingErrorPageDiagnostic():void {
		$sut = $this->createDispatcher(production: false);
		$this->setResponseStatus($sut, 404);

		$response = $sut->generateBasicErrorResponse(
			new HttpNotFound(),
			new ErrorPageNotFoundException(),
		);

		$body = (string)$response->getBody();
		self::assertStringNotContainsString("Failed to render framework error response", $body);
	}

	public function testGenerateBasicErrorResponse_inDevelopmentIncludesTraceUntilInjectorFrame():void {
		$sut = $this->createDispatcher(production: false);
		$this->setResponseStatus($sut, 500);

		$throwable = $this->createExceptionWithTrace(
			"boom",
			"/tmp/app/Page.php",
			44,
			[
			[
				"file" => "/tmp/app/Before.php",
				"line" => 10,
				"function" => "before",
			],
			[
				"file" => "/tmp/vendor/phpgt/servicecontainer/src/Injector.php",
				"line" => 20,
				"function" => "invoke",
			],
			[
				"file" => "/tmp/app/After.php",
				"line" => 30,
				"function" => "after",
			],
		]);

		$response = $sut->generateBasicErrorResponse(
			$throwable,
			new Exception("template exploded"),
		);
		$body = (string)$response->getBody();

		self::assertSame(500, $response->getStatusCode());
		self::assertStringContainsString("/tmp/app/Page.php:44", $body);
		self::assertStringContainsString("#0", $body);
		self::assertStringContainsString("file:\t/tmp/app/Before.php", $body);
		self::assertStringNotContainsString("After.php", $body);
		self::assertStringContainsString("Failed to render framework error response", $body);
		self::assertStringContainsString("template exploded", $body);
	}

	public function testGenerateBasicErrorResponse_inProductionOmitsDebugDetail():void {
		$sut = $this->createDispatcher(production: true);
		$this->setResponseStatus($sut, 500);

		$response = $sut->generateBasicErrorResponse(
			new Exception("boom"),
			new Exception("inner"),
		);

		$body = (string)$response->getBody();
		self::assertSame(500, $response->getStatusCode());
		self::assertStringContainsString("boom", $body);
		self::assertStringNotContainsString(__FILE__, $body);
		self::assertStringNotContainsString("#0", $body);
		self::assertStringNotContainsString("inner", $body);
	}

	public function testGenerateBasicErrorResponse_forJsonViewReturnsJson():void {
		$sut = $this->createDispatcher(
			production: true,
			view: new JSONView(new Stream()),
			viewModel: new JSONDocument(),
		);
		$this->setResponseStatus($sut, 500);

		$response = $sut->generateBasicErrorResponse(
			new Exception("missing parameter: name"),
			new Exception("inner"),
		);

		self::assertSame(500, $response->getStatusCode());
		self::assertSame("application/json", $response->getHeaderLine("Content-Type"));
		self::assertSame(
			[
				"error" => "missing parameter: name",
				"status" => 500,
				"type" => Exception::class,
			],
			json_decode((string)$response->getBody(), true),
		);
		self::assertStringEndsWith("\n", (string)$response->getBody());
	}

	public function testGenerateBasicErrorResponse_forJsonViewUsesStatusTextWhenThrowableMessageIsEmpty():void {
		$sut = $this->createDispatcher(
			production: true,
			view: new JSONView(new Stream()),
			viewModel: new JSONDocument(),
		);
		$this->setResponseStatus($sut, 500);

		$response = $sut->generateBasicErrorResponse(
			new Exception(),
			new Exception("inner"),
		);

		self::assertSame(
			"Internal Server Error",
			json_decode((string)$response->getBody(), true)["error"],
		);
	}

	public function testGenerateBasicErrorResponse_defaultsToThrowableHttpCodeWhenResponseStatusUnset():void {
		$sut = $this->createDispatcher(production: false);

		$throwable = new class("CSRF Token not found") extends ResponseStatusException {
			public function getHttpCode():int {
				return StatusCode::FORBIDDEN;
			}
		};

		$response = $sut->generateBasicErrorResponse(
			$throwable,
			new Exception("inner"),
		);

		$body = (string)$response->getBody();
		self::assertSame(StatusCode::FORBIDDEN, $response->getStatusCode());
		self::assertStringContainsString("Error 403", $body);
		self::assertStringContainsString("CSRF Token not found", $body);
	}

	public function testGenerateResponse_injectsCsrfTokenIntoPostForms():void {
		$viewModel = new HTMLDocument(
			'<!doctype html><html><head></head><body>'
			. '<form method="post"><button>Save</button></form>'
			. '<form method="get"><button>Search</button></form>'
			. '</body></html>'
		);
		$sessionState = [];
		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())
			->method("stream")
			->willReturnCallback(function(HTMLView $view, HTMLDocument $document)use(&$sessionState):void {
				$postForm = $document->querySelector("form[method='post']");
				self::assertInstanceOf(Element::class, $postForm);
				$tokenInput = $postForm->querySelector("input[name='csrf-token'][type='hidden']");
				self::assertInstanceOf(Element::class, $tokenInput);

				$metaToken = $document->querySelector("meta[name='csrf-token']");
				self::assertInstanceOf(Element::class, $metaToken);
				self::assertSame(
					$tokenInput->getAttribute("value"),
					$metaToken->getAttribute("content"),
				);

				$getForm = $document->querySelector("form[method='get']");
				self::assertInstanceOf(Element::class, $getForm);
				self::assertNull($getForm->querySelector("input[name='csrf-token']"));
				self::assertArrayHasKey($tokenInput->getAttribute("value"), $sessionState["tokenList"]);
			});

		$sut = $this->createDispatcher(
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			sessionInit: $this->createSessionInitWithState($sessionState),
			viewStreamer: $viewStreamer,
		);

		$sut->generateResponse();
	}

	public function testGenerateResponse_verifiesValidCsrfTokenBeforeLogic():void {
		$token = "CSRF_valid-token";
		$sessionState = [
			"tokenList" => [$token => null],
		];
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->expects(self::exactly(3))
			->method("invoke")
			->willReturnCallback(fn():\Generator => $this->emptyGenerator());

		$sut = $this->createDispatcher(
			request: $this->createRequest("/page/", "POST"),
			globals: $this->createGlobals(post: ["csrf-token" => $token]),
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			logicExecutor: $logicExecutor,
			sessionInit: $this->createSessionInitWithState($sessionState),
		);

		$response = $sut->generateResponse();

		self::assertSame(StatusCode::OK, $response->getStatusCode());
		self::assertIsInt($sessionState["tokenList"][$token]);
	}

	public function testGenerateResponse_doesNotConsumeCsrfTokenWhenLogicThrows():void {
		$token = "CSRF_valid-token";
		$sessionState = [
			"tokenList" => [$token => null],
		];
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name):\Generator {
				if($name === "go") {
					throw new Exception("post failed");
				}

				if(false) {
					yield "";
				}
			});

		$sut = $this->createDispatcher(
			request: $this->createRequest("/page/", "POST"),
			globals: $this->createGlobals(post: ["csrf-token" => $token]),
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			logicExecutor: $logicExecutor,
			sessionInit: $this->createSessionInitWithState($sessionState),
		);

		try {
			$sut->generateResponse();
			self::fail("Expected page logic to throw.");
		}
		catch(Exception $exception) {
			self::assertSame("post failed", $exception->getMessage());
		}

		self::assertNull($sessionState["tokenList"][$token]);
	}

	public function testGenerateResponse_throwsForbiddenOnInvalidCsrfToken():void {
		$this->resetLoggerState();
		LogConfig::addHandler(new TestLogHandler());
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->expects(self::never())
			->method("invoke");
		$sessionState = [
			"tokenList" => ["CSRF_other-token" => null],
		];

		$sut = $this->createDispatcher(
			request: $this->createRequest("/page/", "POST"),
			globals: $this->createGlobals(post: ["csrf-token" => "CSRF_invalid-token"]),
			viewAssembly: $this->createAssembly("/tmp/page.html"),
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			logicExecutor: $logicExecutor,
			sessionInit: $this->createSessionInitWithState($sessionState),
		);

		try {
			$sut->generateResponse();
			self::fail("Expected invalid CSRF token to abort the request.");
		}
		catch(ResponseStatusException $exception) {
			self::assertSame(StatusCode::FORBIDDEN, $exception->getHttpCode());
			self::assertSame(StatusCode::FORBIDDEN, $exception->getCode());
			self::assertStringContainsString("CSRF", $exception->getMessage());
		}

		self::assertCount(1, TestLogHandler::$records);
		self::assertSame("WARNING", TestLogHandler::$records[0]["level"]);
		self::assertStringContainsString("CSRF verification failed", TestLogHandler::$records[0]["message"]);
		self::assertSame("/page/", TestLogHandler::$records[0]["context"]["uri"]);
	}

	#[DataProvider("lifecycleFailures")]
	public function testProcessResponse_attemptsEveryLifecycleBeforeRethrowingFirstFailure(
		string $failedAssembly,
		string $failedFunction,
		bool $phpError,
	):void {
		$viewModel = new HTMLDocument("<!doctype html><body><widget-one></widget-one><widget-two></widget-two><widget-three></widget-three></body>");
		$processor = $this->createComponentProcessor($viewModel, "widget-one", "widget-two", "widget-three");
		$failure = $phpError ? new \Error("logic failed") : new Exception("logic failed");
		$invocations = [];
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use(&$invocations, $failedAssembly, $failedFunction, $failure):\Generator {
				$path = $assembly->current();
				$invocations[] = [$path, $name];
				if($path === "/tmp/$failedAssembly.php" && $name === $failedFunction) {
					throw $failure;
				}

				yield "$path::$name()";
			});
		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::never())->method("stream");
		$sut = $this->createDispatcher(
			input: new Input(["do" => "save"]),
			viewModel: $viewModel,
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			viewModelProcessor: $processor,
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
		);

		$caught = null;
		try {
			$sut->processResponse();
		}
		catch(\Throwable $throwable) {
			$caught = $throwable;
		}

		$expectedInvocations = [];
		foreach(["widget-one", "widget-two", "widget-three", "page"] as $assemblyName) {
			foreach(["go_before", "do_save", "go", "go_after"] as $functionName) {
				$expectedInvocations[] = ["/tmp/$assemblyName.php", $functionName];
				if($assemblyName === $failedAssembly && $functionName === $failedFunction) {
					break;
				}
			}
		}

		self::assertSame($expectedInvocations, $invocations);
		self::assertSame($failure, $caught);
	}

	public static function lifecycleFailures():iterable {
		foreach(["widget-one", "widget-two", "widget-three", "page"] as $assembly) {
			foreach(["go_before", "do_save", "go", "go_after"] as $function) {
				foreach([false, true] as $phpError) {
					$type = $phpError ? "Error" : "Exception";
					yield "$assembly $function $type" => [$assembly, $function, $phpError];
				}
			}
		}
	}

	public function testProcessResponse_preservesFirstFailureAndLogsLaterFailures():void {
		$this->resetLoggerState();
		LogConfig::addHandler(new TestLogHandler());
		$viewModel = new HTMLDocument("<!doctype html><body><widget-one></widget-one><widget-two></widget-two><widget-three></widget-three></body>");
		$processor = $this->createComponentProcessor($viewModel, "widget-one", "widget-two", "widget-three");
		$firstFailure = new Exception("first component failed");
		$failures = [
			"/tmp/widget-one.php" => $firstFailure,
			"/tmp/widget-two.php" => new \Error("second component failed"),
			"/tmp/page.php" => new Exception("page failed afterwards"),
		];
		$completed = [];
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use($failures, &$completed):\Generator {
				$path = $assembly->current();
				if($name === "go" && isset($failures[$path])) {
					throw $failures[$path];
				}
				if($name === "go_after") {
					$completed[] = $path;
				}

				yield "$path::$name()";
			});
		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::never())->method("stream");
		$sut = $this->createDispatcher(
			viewModel: $viewModel,
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			viewModelProcessor: $processor,
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
		);

		$caught = null;
		try {
			$sut->processResponse();
		}
		catch(\Throwable $throwable) {
			$caught = $throwable;
		}

		self::assertSame($firstFailure, $caught);
		self::assertSame(["/tmp/widget-three.php"], $completed);
		$loggedFailures = print_r(TestLogHandler::$records, true);
		self::assertStringContainsString("second component failed", $loggedFailures);
		self::assertStringContainsString("page failed afterwards", $loggedFailures);
	}

	#[DataProvider("errorPageActions")]
	public function testGenerateErrorResponse_rendersAllLifecyclesWithoutReplayingActions(?string $submittedComponent):void {
		$viewModel = new HTMLDocument("<!doctype html><body><widget-one></widget-one><widget-two></widget-two></body>");
		$processor = $this->createComponentProcessor($viewModel, "widget-one", "widget-two");
		$body = ["do" => "save"];
		if($submittedComponent !== null) {
			$body["__component"] = $submittedComponent;
		}

		$invocations = [];
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use(&$invocations):\Generator {
				$invocations[] = [$assembly->current(), $name];
				yield "{$assembly->current()}::$name()";
			});
		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())->method("stream");
		$sut = $this->createDispatcher(
			request: $this->createRequest("/page/", "POST"),
			input: new Input([], $body, requestMethod: "POST"),
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/500.html"),
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			viewModelInit: $this->createViewModelInit($processor, true),
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
		);

		$response = $sut->generateErrorResponse(new Exception("original failure"));

		self::assertSame(StatusCode::INTERNAL_SERVER_ERROR, $response->getStatusCode());
		self::assertSame([
			["/tmp/widget-one.php", "go_before"],
			["/tmp/widget-one.php", "go"],
			["/tmp/widget-one.php", "go_after"],
			["/tmp/widget-two.php", "go_before"],
			["/tmp/widget-two.php", "go"],
			["/tmp/widget-two.php", "go_after"],
			["/tmp/page.php", "go_before"],
			["/tmp/page.php", "go"],
			["/tmp/page.php", "go_after"],
		], $invocations);
	}

	public static function errorPageActions():iterable {
		yield "page form" => [null];
		yield "component form" => ["widget-one"];
	}

	#[DataProvider("errorResponseStatuses")]
	public function testGenerateErrorResponse_logsSecondaryFailureAndContinuesRendering(\Throwable $originalFailure, int $expectedStatus):void {
		$this->resetLoggerState();
		LogConfig::addHandler(new TestLogHandler());
		$viewModel = new HTMLDocument("<!doctype html><body><widget-one></widget-one><global-header></global-header><p data-bind:text></p></body>");
		$processor = $this->createComponentProcessor($viewModel, "widget-one", "global-header");
		$completed = [];
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use(&$completed):\Generator {
				$path = $assembly->current();
				if($path === "/tmp/widget-one.php" && $name === "go") {
					throw new Exception("error-page component failed");
				}
				if($name === "go_after") {
					$completed[] = $path;
				}

				yield "$path::$name()";
			});
		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::once())->method("stream");
		$sut = $this->createDispatcher(
			viewModel: $viewModel,
			viewAssembly: $this->createAssembly("/tmp/error.html"),
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			viewModelInit: $this->createViewModelInit($processor, true),
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
		);

		$response = $sut->generateErrorResponse($originalFailure);

		self::assertSame(["/tmp/global-header.php", "/tmp/page.php"], $completed);
		self::assertSame($expectedStatus, $response->getStatusCode());
		self::assertSame($originalFailure->getMessage(), $viewModel->querySelector("p")->textContent);
		self::assertStringContainsString("error-page component failed", print_r(TestLogHandler::$records, true));
	}

	public static function errorResponseStatuses():iterable {
		yield "server error" => [new Exception("original server failure"), StatusCode::INTERNAL_SERVER_ERROR];
		yield "HTTP error" => [new HttpNotFound("original missing resource"), StatusCode::NOT_FOUND];
	}

	#[DataProvider("redirectModes")]
	public function testProcessResponse_componentRedirectInterruptsImmediately(bool $errorMode):void {
		$viewModel = new HTMLDocument("<!doctype html><body><widget-one></widget-one><widget-two></widget-two></body>");
		$processor = $this->createComponentProcessor($viewModel, "widget-one", "widget-two");
		$invocations = [];
		$response = null;
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use(&$invocations, &$response):\Generator {
				$invocations[] = [$assembly->current(), $name];
				if($assembly->current() === "/tmp/widget-one.php" && $name === "go") {
					$response->redirect("/destination/");
				}

				yield "{$assembly->current()}::$name()";
			});
		$viewStreamer = $this->createMock(ViewStreamer::class);
		$viewStreamer->expects(self::never())->method("stream");
		$sut = $this->createDispatcher(
			viewModel: $viewModel,
			logicAssembly: $this->createAssembly("/tmp/page.php"),
			viewModelInit: $this->createViewModelInit($processor, true),
			logicExecutor: $logicExecutor,
			viewStreamer: $viewStreamer,
		);
		$response = $this->getPrivateProperty($sut, "response");

		$sut->processResponse($errorMode ? new Exception("original failure") : null);

		self::assertSame([
			["/tmp/widget-one.php", "go_before"],
			["/tmp/widget-one.php", "go"],
		], $invocations);
		self::assertSame("/destination/", $response->getHeaderLine("Location"));
	}

	public static function redirectModes():iterable {
		yield "normal response" => [false];
		yield "error response" => [true];
	}

	#[DataProvider("nativeStatusPhases")]
	public function testGenerateResponse_importsNativeStatusChanges(string $phase):void {
		$originalStatus = http_response_code();
		http_response_code(StatusCode::OK);
		$sut = null;
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name)use($phase, &$sut):\Generator {
				if($name === $phase) {
					http_response_code(StatusCode::ACCEPTED);
				}
				elseif(http_response_code() === StatusCode::ACCEPTED) {
					$container = $this->getPrivateProperty($sut, "serviceContainer");
					self::assertSame(StatusCode::ACCEPTED, $container->get(Response::class)->getStatusCode());
				}
				yield "{$assembly->current()}::$name()";
			});

		try {
			$sut = $this->createDispatcher(
				logicAssembly: $this->createAssembly("/tmp/page.php"),
				logicExecutor: $logicExecutor,
			);
			self::assertSame(StatusCode::ACCEPTED, $sut->generateResponse()->getStatusCode());
		}
		finally {
			http_response_code($originalStatus ?: StatusCode::OK);
		}
	}

	public static function nativeStatusPhases():iterable {
		yield "before" => ["go_before"];
		yield "main" => ["go"];
		yield "after" => ["go_after"];
	}

	public function testGenerateResponse_preservesResponseWhenNativeStatusChangesToMatch():void {
		$originalStatus = http_response_code();
		http_response_code(StatusCode::OK);
		$logicExecutor = $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(function(Assembly $assembly, string $name):\Generator {
				if($name === "go") {
					http_response_code(StatusCode::ACCEPTED);
				}
				yield from [];
			});

		try {
			$sut = $this->createDispatcher(
				logicAssembly: $this->createAssembly("/tmp/page.php"),
				logicExecutor: $logicExecutor,
			);
			$response = new Response(StatusCode::ACCEPTED);
			$this->setPrivateProperty($sut, "response", $response);
			$container = $this->getPrivateProperty($sut, "serviceContainer");
			$container->set($response);

			self::assertSame($response, $sut->generateResponse());
			self::assertSame($response, $container->get(Response::class));
			self::assertSame(StatusCode::ACCEPTED, $response->getStatusCode());
		}
		finally {
			http_response_code($originalStatus ?: StatusCode::OK);
		}
	}

	public function testGenerateResponse_apiSchema_missingOptionalSchemaAllowsExistingEndpoint():void {
		[$sut, $stream] = $this->createSchemaDispatcher(null);
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
		self::assertSame('{"ok":true}', trim((string)$stream));
	}

	public function testGenerateResponse_apiSchema_missingRequiredSchemaFailsBeforeLogic():void {
		[$sut, $stream] = $this->createSchemaDispatcher(null, required: true, execute: false);
		$this->assertSchemaFailure($sut, 500, "api-schema-required");
		self::assertSame("", (string)$stream);
	}

	#[DataProvider("apiSchemaExtensions")]
	public function testGenerateResponse_apiSchema_validatesEachConfiguredExtension(string $extension):void {
		[$sut] = $this->createSchemaDispatcher(["request" => false], extension: $extension, execute: false);
		$this->assertSchemaFailure($sut, 400, "api-schema-request-invalid");
	}

	public static function apiSchemaExtensions():array {
		return [["json"], ["schema.json"], ["jsonschema"], ["contract"]];
	}

	public function testGenerateResponse_apiSchema_genericRequestValidatesQueryBodyAndHeaders():void {
		$schema = ["type" => "object", "required" => ["query", "body", "headers"], "properties" => [
			"query" => ["type" => "object", "required" => ["page"], "properties" => ["page" => ["const" => "1"]]],
			"body" => ["type" => "object", "required" => ["name"], "properties" => ["name" => ["const" => "Alice"]]],
			"headers" => ["type" => "object", "required" => ["authorization"], "properties" => ["authorization" => ["const" => "Bearer token"]]],
		]];
		[$sut] = $this->createSchemaDispatcher(["request" => $schema], method: "POST", query: ["page" => "1"], body: ["name" => "Alice"], headers: ["Authorization" => "Bearer token"]);
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	#[DataProvider("apiSchemaMethods")]
	public function testGenerateResponse_apiSchema_methodRequestReplacesGenericAndResponseFallsBack(string $method):void {
		[$sut] = $this->createSchemaDispatcher([
			"request" => false, "request-" . strtolower($method) => true,
			"response" => ["type" => "object", "required" => ["ok"]],
		], method: $method);
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	public static function apiSchemaMethods():array {
		return [["GET"], ["POST"], ["PUT"], ["PATCH"], ["DELETE"], ["OPTIONS"], ["HEAD"]];
	}

	public function testGenerateResponse_apiSchema_requestFailureDoesNotRunAnyLogic():void {
		[$sut, $stream] = $this->createSchemaDispatcher(["request" => ["properties" => ["body" => ["required" => ["name"]]]]], execute: false);
		$error = $this->assertSchemaFailure($sut, 400, "api-schema-request-invalid");
		self::assertArrayHasKey("/body/name", $error["errors"]);
		self::assertSame("", (string)$stream);
	}

	public function testGenerateResponse_apiSchema_invalidResponseIsNeverStreamed():void {
		[$sut, $stream] = $this->createSchemaDispatcher(["response" => ["required" => ["missing"]]]);
		$error = $this->assertSchemaFailure($sut, 500, "api-schema-response-invalid");
		self::assertArrayNotHasKey("errors", $error);
		self::assertSame("", (string)$stream);
	}

	public function testGenerateResponse_apiSchema_methodResponseReplacesGeneric():void {
		[$sut] = $this->createSchemaDispatcher(["response" => false, "response-post" => true], method: "POST");
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	public function testGenerateResponse_apiSchema_errorCallbackIsValidatedBeforeFinishing():void {
		[$sut, $stream] = $this->createSchemaDispatcher(["response-error" => false], documentError: true);
		$this->assertSchemaFailure($sut, 500, "api-schema-response-invalid");
		self::assertSame("", (string)$stream);
	}

	public function testGenerateResponse_apiSchema_validErrorUsesErrorDefinition():void {
		[$sut, $stream] = $this->createSchemaDispatcher([
			"response" => false, "response-error" => ["required" => ["error"]],
		], documentError: true);
		self::assertSame(409, $sut->generateResponse()->getStatusCode());
		self::assertSame('{"error":"Conflict"}', trim((string)$stream));
	}

	public function testGenerateResponse_apiSchema_relativeReferencesResolveFromOriginalDocument():void {
		[$sut] = $this->createSchemaDispatcher([
			"request" => ["\$ref" => "shared.json#/definitions/empty-request"],
			"response" => ["\$ref" => "#/definitions/result"],
			"result" => ["required" => ["ok"]],
		]);
		$directory = dirname($this->apiSchemaFiles[0]);
		$this->writeApiSchemaFile("$directory/shared.json", json_encode(["definitions" => ["empty-request" => ["type" => "object"]]]));
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	public function testGenerateResponse_apiSchema_malformedSchemaIsServerFailure():void {
		[$sut] = $this->createSchemaDispatcher("{broken", execute: false);
		$this->assertSchemaFailure($sut, 500, "api-schema-invalid");
	}

	public function testGenerateResponse_apiSchema_invalidSchemaKeywordIsServerFailure():void {
		[$sut] = $this->createSchemaDispatcher(["request" => ["type" => "not-a-type"]], execute: false);
		$this->assertSchemaFailure($sut, 500, "api-schema-invalid");
	}

	public function testGenerateResponse_apiSchema_unresolvedReferenceIsServerFailure():void {
		[$sut] = $this->createSchemaDispatcher(["request" => ["\$ref" => "missing.json"]], execute: false);
		$this->assertSchemaFailure($sut, 500, "api-schema-invalid");
	}

	public function testGenerateResponse_apiSchema_jsonBodyPreservesTypesAndStreamPosition():void {
		[$sut] = $this->createSchemaDispatcher(["request" => ["properties" => ["body" => ["type" => "object", "required" => ["count"], "properties" => ["count" => ["type" => "integer"]]]]]],
			method: "PUT", headers: ["Content-Type" => "application/json; charset=utf-8"], rawBody: '{"count":3}');
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	#[DataProvider("apiSchemaJsonBodies")]
	public function testGenerateResponse_apiSchema_preservesJsonBodyTypes(string $json, string $type):void {
		[$sut] = $this->createSchemaDispatcher([
			"request" => ["properties" => ["body" => [
				"type" => $type,
				"const" => json_decode($json, flags: JSON_THROW_ON_ERROR),
			]]],
		], method: "POST", headers: ["Content-Type" => "application/json"], rawBody: $json);
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	public static function apiSchemaJsonBodies():array {
		return [
			"empty object" => ["{}", "object"],
			"nested object" => ['{"nested":{"count":3}}', "object"],
			"array" => ['[1,{"name":"Alice"},null]', "array"],
			"empty array" => ["[]", "array"],
			"empty array with whitespace" => [" [ \n ] ", "array"],
			"integer" => ["3", "integer"],
			"number" => ["1.5", "number"],
			"string" => ['"Alice"', "string"],
			"boolean" => ["false", "boolean"],
			"null" => ["null", "null"],
		];
	}

	#[DataProvider("apiSchemaInvalidDocuments")]
	public function testGenerateResponse_apiSchema_rejectsInvalidDocumentStructure(string $json):void {
		[$sut] = $this->createSchemaDispatcher($json, execute: false);
		$this->assertSchemaFailure($sut, 500, "api-schema-invalid");
	}

	public static function apiSchemaInvalidDocuments():array {
		return [["null"], ["false"], ["[]"], ["{}"], ['{"definitions":null}'], ['{"definitions":[]}'], ['{"definitions":false}']];
	}

	public function testGenerateResponse_apiSchema_malformedJsonIsClientFailure():void {
		[$sut] = $this->createSchemaDispatcher(["request" => true], method: "POST", headers: ["Content-Type" => "application/json"], rawBody: '{broken', execute: false);
		$this->assertSchemaFailure($sut, 400, "api-schema-request-invalid");
	}

	public function testGenerateResponse_apiSchema_optionalDirectionsAreIndependent():void {
		[$sut] = $this->createSchemaDispatcher(["response" => true], method: "PUT");
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	public function testGenerateResponse_apiSchema_extensionOrderIsDeterministic():void {
		[$sut] = $this->createSchemaDispatcher(["request" => true], extension: "json");
		$file = substr($this->apiSchemaFiles[0], 0, -5) . ".schema.json";
		$this->writeApiSchemaFile($file, json_encode(["definitions" => ["request" => false]]));
		self::assertSame(200, $sut->generateResponse()->getStatusCode());
	}

	/** @var list<string> */
	private array $apiSchemaFiles = [];
	/** @var list<string> */
	private array $apiSchemaDirectories = [];

	private function writeApiSchemaFile(string $file, string $content):void {
		file_put_contents($file, $content);
		$this->apiSchemaFiles[] = $file;
	}

	/** @return array{Dispatcher, Stream} */
	private function createSchemaDispatcher(
		array|string|null $definitions,
		string $method = "GET",
		bool $required = false,
		string $extension = "schema.json",
		bool $execute = true,
		array $query = [],
		array $body = [],
		array $headers = [],
		?string $rawBody = null,
		bool $documentError = false,
	):array {
		$directory = sys_get_temp_dir() . "/webengine-schema-" . bin2hex(random_bytes(8));
		mkdir($directory);
		$this->apiSchemaDirectories[] = $directory;
		if($definitions !== null) {
			$this->writeApiSchemaFile("$directory/endpoint.$extension", is_string($definitions) ? $definitions : json_encode([
				"\$schema" => "http://json-schema.org/draft-07/schema#", "definitions" => $definitions,
			], JSON_THROW_ON_ERROR));
		}
		$config = $this->createConfig();
		// A separate mock avoids replacing the helper's default stubs.
		$schemaConfig = $this->createStub(Config::class);
		$schemaConfig->method("getString")->willReturnCallback(fn(string $key) => $key === "view.api_schema_extension" ? "json,schema.json,jsonschema,contract" : $config->getString($key));
		$schemaConfig->method("getBool")->willReturnCallback(fn(string $key) => $key === "view.api_schema_required" ? $required : $config->getBool($key));
		$schemaConfig->method("getInt")->willReturnCallback($config->getInt(...));
		$request = new Request($method === "PATCH" ? "POST" : $method, new Uri("https://example.test/endpoint/"), new \GT\Http\Header\RequestHeaders($headers));
		if($method === "PATCH") {
			$request = $this->createConfiguredStub(Request::class, ["getMethod" => "PATCH", "getUri" => new Uri("https://example.test/endpoint/"), "getHeaders" => [], "getHeaderLine" => ""]);
		}
		$stream = new Stream();
		$document = new JSONDocument();
		$bodyPath = "php://memory";
		if($rawBody !== null) {
			$bodyPath = "$directory/body";
			$this->writeApiSchemaFile($bodyPath, $rawBody);
		}
		$input = new Input($query, $body, bodyPath: $bodyPath, requestMethod: $method);
		$executor = $this->createMock(LogicExecutor::class);
		$executor->expects($execute ? self::atLeastOnce() : self::never())->method("invoke")->willReturnCallback(function($assembly, $phase) use ($document, $documentError, $input, $rawBody):\Generator {
			if($phase === "go") {
				if($rawBody !== null) {
					self::assertSame(0, $input->getStream()->tell());
					self::assertSame($rawBody, $input->getStream()->getContents());
				}
				if($documentError) {
					$document->error("Conflict", 409);
				}
				else {
					$document->set("ok", true);
				}
			}
			if(false) {
				yield "";
			}
		});
		$modelInit = $this->createConfiguredStub(ViewModelInit::class, ["getViewModelProcessor" => null]);
		$sut = $this->createDispatcher(config: $schemaConfig, request: $request, input: $input, viewModelInit: $modelInit,
			view: new JSONView($stream), viewModel: $document,
			logicAssembly: $this->createAssembly("$directory/endpoint.php"), logicExecutor: $executor,
			viewStreamer: new ViewStreamer());
		return [$sut, $stream];
	}

	private function assertSchemaFailure(Dispatcher $sut, int $status, string $code):array {
		$response = $sut->generateResponse();
		self::assertSame($status, $response->getStatusCode());
		self::assertSame("application/json", $response->getHeaderLine("Content-Type"));
		$error = json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame($code, $error["code"]);
		return $error;
	}

	#[DataProvider("schemaEndpointPaths")]
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function testGenerateResponse_usesMatchedEndpointSchema(string $uri, string $endpoint):void {
		$sut = $this->createRoutedSchemaDispatcher($uri, $endpoint);

		$response = $sut->generateResponse();

		self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
		self::assertSame('{"value":"ok"}', trim((string)$response->getBody()));
		self::assertFileExists("executed");
	}

	/** @return array<string, array{string, string}> */
	public static function schemaEndpointPaths():array {
		return [
			"simple" => ["/endpoint/", "api/endpoint"],
			"index" => ["/endpoint/", "api/endpoint/index"],
			"dynamic" => ["/people/alice/", "api/people/@person"],
			"root index" => ["/", "api/index"],
		];
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function testGenerateResponse_invalidRequestStopsCommonAndEndpointLogic():void {
		$sut = $this->createRoutedSchemaDispatcher("/endpoint/", "api/endpoint", value: "wrong");

		$response = $sut->generateResponse();

		self::assertSame(400, $response->getStatusCode());
		self::assertSame("api-schema-request-invalid", json_decode((string)$response->getBody())->code);
		self::assertFileDoesNotExist("executed");
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	public function testGenerateResponse_invalidSchemaResponseIsReplaced():void {
		$sut = $this->createRoutedSchemaDispatcher("/endpoint/", "api/endpoint", expectedResponseValue: "wrong");

		$response = $sut->generateResponse();

		self::assertSame(500, $response->getStatusCode());
		self::assertSame([
			"error" => "Response does not match API schema.",
			"code" => "api-schema-response-invalid",
		], json_decode((string)$response->getBody(), true));
	}

	private ?string $routingDirectory = null;
	private ?string $originalRoutingDirectory = null;

	private function createRoutedSchemaDispatcher(
		string $uri,
		string $endpoint,
		string $value = "ok",
		string $expectedResponseValue = "ok",
	):Dispatcher {
		$this->originalRoutingDirectory = getcwd();
		$this->routingDirectory = sys_get_temp_dir() . "/webengine-schema-routing-" . bin2hex(random_bytes(8));
		$directory = $this->routingDirectory;
		$root = dirname(__DIR__, 3);
		mkdir("$directory/" . dirname($endpoint), recursive: true);

		$commonLogic = <<<'PHP_FIXTURE'
<?php
function go_before():void {
	file_put_contents("executed", "yes");
}
PHP_FIXTURE;
		$endpointLogic = <<<'PHP_FIXTURE'
<?php
use GT\Json\Schema\JSONDocument;

function go(JSONDocument $document):void {
	$document->set("value", "ok");
}
PHP_FIXTURE;
		file_put_contents("$directory/config.ini", "[app]\nnamespace=SchemaRoutingFixture\n[view]\napi_schema_required=true\n");
		file_put_contents("$directory/api/_common.php", $commonLogic);
		file_put_contents("$directory/$endpoint.php", $endpointLogic);
		file_put_contents("$directory/$endpoint.schema.json", json_encode([
			"\$schema" => "http://json-schema.org/draft-07/schema#",
			"definitions" => [
				"request-post" => ["properties" => ["body" => ["properties" => ["value" => ["const" => "ok"]]]]],
				"response" => ["properties" => ["value" => ["const" => $expectedResponseValue]]],
			],
		], JSON_THROW_ON_ERROR));
		symlink("$root/vendor", "$directory/vendor");

		$config = \GT\Config\ConfigFactory::createForProject($directory, "$root/config.default.ini");
		chdir($directory);

		$sessionInit = $this->createStub(SessionInit::class);
		$sessionInit->method("getSession")->willReturn($this->createStub(Session::class));

		return new Dispatcher(
			$config,
			new Request("POST", new Uri("https://example.test$uri"), new \GT\Http\Header\RequestHeaders(["Accept" => "application/json"])),
			["_GET" => [], "_POST" => ["value" => $value], "_FILES" => [], "_COOKIE" => [], "_SERVER" => []],
			static fn() => null,
			sessionInit: $sessionInit,
		);
	}

	private function removeRoutingFixture():void {
		if($this->routingDirectory === null) {
			return;
		}

		chdir($this->originalRoutingDirectory);
		$directory = $this->routingDirectory;
		if(is_link("$directory/vendor")) {
			unlink("$directory/vendor");
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach($iterator as $file) {
			if($file->isDir()) {
				rmdir($file->getPathname());
			}
			else {
				unlink($file->getPathname());
			}
		}

		rmdir($directory);
	}

	private function createComponentProcessor(HTMLDocument $viewModel, string ...$names):ViewModelProcessor {
		$componentList = new LogicAssemblyComponentList();
		foreach($names as $name) {
			$component = $viewModel->querySelector($name);
			self::assertInstanceOf(Element::class, $component);
			$componentList->addAssemblyComponent($this->createAssembly("/tmp/$name.php"), $component);
		}

		$processor = $this->createMock(ViewModelProcessor::class);
		$processor->method("processPartialContent")->willReturn($componentList);
		return $processor;
	}

	private function createDispatcher(
		bool $production = false,
		?Config $config = null,
		?Request $request = null,
		?array $globals = null,
		?Input $input = null,
		NullView|JSONView|HTMLView|null $view = null,
		HTMLDocument|JSONDocument|null $viewModel = null,
		?Assembly $viewAssembly = null,
		?Assembly $logicAssembly = null,
		?ViewModelProcessor $viewModelProcessor = null,
		?ViewModelInit $viewModelInit = null,
		?LogicExecutor $logicExecutor = null,
		?ViewStreamer $viewStreamer = null,
		?HeaderManager $headerManager = null,
		?SessionInit $sessionInit = null,
		?\Closure $finishCallback = null,
	):Dispatcher {
		$config ??= $this->createConfig($production);
		$request ??= $this->createRequest("/page/");
		$globals ??= $this->createGlobals();
		$input ??= new Input(
			$globals["_GET"],
			$globals["_POST"],
			$globals["_FILES"],
			requestMethod: $request->getMethod(),
		);
		$view ??= new HTMLView(new Stream());
		$viewModel ??= new HTMLDocument("<!doctype html><body></body>");
		$viewAssembly ??= new Assembly();
		$logicAssembly ??= new Assembly();
		$viewModelProcessor ??= $this->createConfiguredMock(ViewModelProcessor::class, [
			"processPartialContent" => new LogicAssemblyComponentList(),
		]);
		$requestInit = $this->createMock(RequestInit::class);
		$requestInit->method("getInput")
			->willReturn($input);
		$requestInit->method("getServerInfo")
			->willReturn(new ServerInfo([]));

		$routerInit = $this->createMock(RouterInit::class);
		$routerInit->method("getView")
			->willReturn($view);
		$routerInit->method("getViewModel")
			->willReturn($viewModel);
		$routerInit->method("getBaseRouter")
			->willReturn($this->createStub(BaseRouter::class));
		$routerInit->method("getDynamicPath")
			->willReturn(new DynamicPath("/page/", $viewAssembly, $logicAssembly));
		$routerInit->method("getViewAssembly")
			->willReturn($viewAssembly);
		$routerInit->method("getLogicAssembly")
			->willReturn($logicAssembly);

		if(!$sessionInit) {
			$sessionInit = $this->createMock(SessionInit::class);
			$sessionInit->method("getSession")
				->willReturn($this->createStub(Session::class));
		}

		$viewModelInit ??= $this->createViewModelInit($viewModelProcessor);

		$appAutoloader = $this->createMock(AppAutoloader::class);
		$appAutoloader->method("setup");
		$logicStreamHandler = $this->createMock(LogicStreamHandler::class);
		$logicStreamHandler->method("setup");
		$logicExecutor ??= $this->createMock(LogicExecutor::class);
		$logicExecutor->method("invoke")
			->willReturnCallback(fn():\Generator => $this->emptyGenerator());
		if(!$viewStreamer) {
			$viewStreamer = $this->createMock(ViewStreamer::class);
			$viewStreamer->method("stream");
		}
		$headerManager ??= $this->createMock(HeaderManager::class);
		$headerManager->method("applyWithHeader")->willReturn(null);

		return new Dispatcher(
			$config,
			$request,
			$globals,
			$finishCallback ?? static fn() => null,
			null,
			$appAutoloader,
			$logicStreamHandler,
			$requestInit,
			$routerInit,
			$sessionInit,
			$viewModelInit,
			$logicExecutor,
			$viewStreamer,
			$headerManager,
		);
	}

	private function createConfig(bool $production = false):Config&MockObject {
		$config = $this->createMock(Config::class);
		$config->method("getString")
			->willReturnCallback(fn(string $key):string => [
				"app.namespace" => "Example\\App",
				"app.class_dir" => "/tmp/classes",
				"router.router_file" => "/tmp/router.php",
				"router.router_class" => "AppRouter",
				"router.default_content_type" => "text/html",
				"session.name" => "TESTSESSID",
				"session.handler" => "FileHandler",
				"session.path" => sys_get_temp_dir(),
				"view.component_directory" => "/tmp/components",
				"view.partial_directory" => "/tmp/partials",
				"app.error_page_dir" => "/error-pages",
				"security.csrf_ignore_path" => "",
				"security.csrf_token_sharing" => "per-page",
			][$key] ?? "");
		$config->method("getBool")
			->willReturnCallback(fn(string $key):?bool => [
				"app.force_trailing_slash" => true,
				"session.use_trans_sid" => false,
				"session.use_cookies" => false,
				"app.production" => $production,
			][$key] ?? null);
		$config->method("getInt")
			->willReturnCallback(fn(string $key):int => [
				"router.redirect_response_code" => 303,
				"security.csrf_max_tokens" => 100,
				"security.csrf_token_length" => 10,
			][$key] ?? 0);
		return $config;
	}

	private function createRequest(string $path, string $method = "GET"):Request&MockObject {
		$request = $this->createMock(Request::class);
		$request->method("getUri")
			->willReturn(new Uri("https://example.test" . $path));
		$request->method("getMethod")
			->willReturn($method);
		return $request;
	}

	/** @return array<string, array<string, string|array<string, string>>> */
	private function createGlobals(
		array $get = [],
		array $post = [],
		array $files = [],
		array $server = [],
		array $cookie = [],
	):array {
		return [
			"_GET" => $get,
			"_POST" => $post,
			"_FILES" => $files,
			"_SERVER" => $server,
			"_COOKIE" => $cookie,
		];
	}

	/** @param array<string, mixed> $sessionState */
	private function createSessionInitWithState(array &$sessionState):SessionInit&MockObject {
		$session = $this->createMock(Session::class);
		$session->method("get")
			->willReturnCallback(function(string $key)use(&$sessionState):mixed {
				return $sessionState[$key] ?? null;
			});
		$session->method("set")
			->willReturnCallback(function(string $key, mixed $value)use(&$sessionState):void {
				$sessionState[$key] = $value;
			});

		$sessionInit = $this->createMock(SessionInit::class);
		$sessionInit->method("getSession")
			->willReturn($session);
		return $sessionInit;
	}

	private function createAssembly(string ...$pathList):Assembly {
		$assembly = new Assembly();
		foreach($pathList as $path) {
			$assembly->add($path);
		}
		return $assembly;
	}

	private function createViewModelInit(
		ViewModelProcessor $processor,
		bool $initialiseBinders = false,
	):ViewModelInit&MockObject {
		$viewModelInit = $this->createMock(ViewModelInit::class);
		$viewModelInit->method("getViewModelProcessor")
			->willReturn($processor);
		$viewModelInit->method("initHTMLDocument")
			->willReturnCallback(function(
				DocumentBinder $documentBinder,
				HTMLAttributeBinder $htmlAttributeBinder,
				ListBinder $listBinder,
				TableBinder $tableBinder,
				ElementBinder $elementBinder,
				PlaceholderBinder $placeholderBinder,
				HTMLAttributeCollection $htmlAttributeCollection,
				ListElementCollection $listElementCollection,
				BindableCache $bindableCache,
			)use($initialiseBinders):void {
				if(!$initialiseBinders) {
					return;
				}

				$htmlAttributeBinder->setDependencies(
					$listBinder,
					$tableBinder,
				);
				$elementBinder->setDependencies(
					$htmlAttributeBinder,
					$htmlAttributeCollection,
					$placeholderBinder,
				);
				$tableBinder->setDependencies(
					$listBinder,
					$listElementCollection,
					$elementBinder,
					$htmlAttributeBinder,
					$htmlAttributeCollection,
					$placeholderBinder,
				);
				$listBinder->setDependencies(
					$elementBinder,
					$listElementCollection,
					$bindableCache,
					$tableBinder,
				);
				$documentBinder->setDependencies(
					$elementBinder,
					$placeholderBinder,
					$tableBinder,
					$listBinder,
					$listElementCollection,
					$bindableCache,
				);
			});
		return $viewModelInit;
	}

	private function setResponseStatus(Dispatcher $dispatcher, int $statusCode):void {
		$response = $this->getPrivateProperty($dispatcher, "response");
		$this->setPrivateProperty($dispatcher, "response", $response->withStatus($statusCode));
	}

	private function getPrivateProperty(object $object, string $name):mixed {
		$reflection = new \ReflectionProperty($object, $name);
		return $reflection->getValue($object);
	}

	private function setPrivateProperty(object $object, string $name, mixed $value):void {
		$reflection = new \ReflectionProperty($object, $name);
		$reflection->setValue($object, $value);
	}

	/** @param array<int, array<string, mixed>> $trace */
	private function createExceptionWithTrace(
		string $message,
		string $file,
		int $line,
		array $trace,
	):Exception {
		$exception = new Exception($message);
		$this->setExceptionProperty($exception, "file", $file);
		$this->setExceptionProperty($exception, "line", $line);
		$this->setExceptionProperty($exception, "trace", $trace);
		return $exception;
	}

	/** @param array<int, array<string, mixed>> $trace */
	private function createResponseStatusException(
		int $statusCode,
		string $message = "",
		string $file = "",
		int $line = 0,
		array $trace = [],
	):ResponseStatusException {
		$exception = new class($statusCode, $message) extends ResponseStatusException {
			public function __construct(
				private readonly int $statusCode,
				string $message = "",
			) {
				parent::__construct($message);
			}

			public function getHttpCode():int {
				return $this->statusCode;
			}
		};

		if($file !== "") {
			$this->setExceptionProperty($exception, "file", $file);
		}
		if($line !== 0) {
			$this->setExceptionProperty($exception, "line", $line);
		}
		if($trace !== []) {
			$this->setExceptionProperty($exception, "trace", $trace);
		}

		return $exception;
	}

	private function setExceptionProperty(\Exception $exception, string $name, mixed $value):void {
		$reflection = new \ReflectionProperty(\Exception::class, $name);
		$reflection->setValue($exception, $value);
	}

	private function resetLoggerState():void {
		TestLogHandler::$records = [];
		$this->setStaticProperty(LogConfig::class, "handlers", []);
		$this->setStaticProperty(LogConfig::class, "handlerMinLevels", []);
		$this->setStaticProperty(LogConfig::class, "handlerMaxLevels", []);
		$this->setStaticProperty(LogConfig::class, "defaultHandlerLevel", "DEBUG");
	}

	private function setStaticProperty(string $className, string $propertyName, mixed $value):void {
		$reflection = new \ReflectionProperty($className, $propertyName);
		$reflection->setValue(null, $value);
	}

	private function emptyGenerator():\Generator {
		if(false) {
			yield "";
		}
	}
}
