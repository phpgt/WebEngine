<?php
namespace GT\WebEngine\Test\Init;

use GT\Session\FileHandler;
use GT\Session\Session;
use GT\Session\SessionSetup;
use GT\WebEngine\Init\SessionInit;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SessionHandlerInterface;

class SessionInitTest extends TestCase {
	private string $tmpDir;
	private array $originalCookie;

	protected function setUp():void {
		parent::setUp();
		$this->tmpDir = sys_get_temp_dir() . "/phpgt-webengine-test--Init-SessionInit-" . uniqid();
		if(!is_dir($this->tmpDir)) {
			mkdir($this->tmpDir, recursive: true);
		}
		$this->originalCookie = $_COOKIE;
	}

	protected function tearDown():void {
		$_COOKIE = $this->originalCookie;
		@rmdir($this->tmpDir);
		parent::tearDown();
	}

	public function testConstruct_buildsSessionFromConfig_andRestoresCookie():void {
		$idString = "abc123sessionid";
		$providedCookie = [
			"GT" => $idString,
		];

		$sessionSetup = self::createMock(SessionSetup::class);
		$sessionSetup->expects(self::once())
			->method("attachHandler");
		$sessionClass = self::createMock(Session::class);
		$sessionClass->expects(self::once())
			->method("getId")
			->willReturn($idString);

		$sut = new SessionInit(
			name: "GT",
			handler: FileHandler::class,
			savePath: $this->tmpDir,
			useTransSid: false,
			useCookies: true,
			currentCookieArray: $providedCookie,
			sessionSetup: $sessionSetup,
			sessionClass: $sessionClass,
		);

		$session = $sut->getSession();
		self::assertSame($idString, $session->getId());
	}

	#[DataProvider("invalidSessionIds")]
	public function testConstruct_rejectsUnsafeCookieBeforeAttachingHandler(mixed $id):void {
		$originalCookie = $_COOKIE;
		$setup = self::createMock(SessionSetup::class);
		$setup->expects(self::never())->method("attachHandler");
		try {
			new SessionInit(
				name: "GT", handler: FileHandler::class, savePath: $this->tmpDir,
				useTransSid: false, useCookies: true,
				currentCookieArray: ["GT" => $id], sessionSetup: $setup,
				sessionClass: CapturingSession::class,
			);
			self::fail("Unsafe session ID was accepted");
		}
		catch(InvalidArgumentException) {
			self::assertSame($originalCookie, $_COOKIE);
		}
	}

	/** @return iterable<string, array{mixed}> */
	public static function invalidSessionIds():iterable {
		foreach([
			"traversal" => "../../page/injected.php",
			"windows" => "..\\..\\page\\injected.php",
			"absolute" => "/tmp/injected",
			"encoded" => "%2e%2e%2fpage%2finjected.php",
			"stream" => "php://filter/resource=page/index.php",
			"null byte" => "abc\0def", "newline" => "abc\n",
			"empty" => "", "too long" => str_repeat("a", 257),
			"array" => ["bad"], "integer" => 123,
		] as $name => $id) {
			yield $name => [$id];
		}
	}

	public function testConstruct_rejectsUrlSessionTraversal():void {
		$originalGet = $_GET;
		$_GET["GT"] = "../../page/injected.php";
		$this->expectException(InvalidArgumentException::class);
		try {
			new SessionInit(
				name: "GT", handler: FileHandler::class, savePath: $this->tmpDir,
				useTransSid: true, useCookies: false,
				sessionClass: CapturingSession::class,
			);
		}
		finally {
			$_GET = $originalGet;
		}
	}

	public function testConstruct_traversalCannotOverwritePage():void {
		mkdir($this->tmpDir . "/page");
		$target = $this->tmpDir . "/page/index.php";
		file_put_contents($target, "original page");
		try {
			new SessionInit(
				name: "GT", handler: FileHandler::class, savePath: $this->tmpDir,
				useTransSid: false, useCookies: true,
				currentCookieArray: ["GT" => "../page/index.php"],
			);
			self::fail("Traversal was accepted");
		}
		catch(InvalidArgumentException) {
			self::assertSame("original page", file_get_contents($target));
			self::assertDirectoryDoesNotExist($this->tmpDir . "/GT");
		}
		finally {
			unlink($target);
			rmdir($this->tmpDir . "/page");
		}
	}

	public function testConstruct_rejectsPostSessionTraversal():void {
		$originalPost = $_POST;
		$_POST["GT"] = "../page/index.php";
		$this->expectException(InvalidArgumentException::class);
		try {
			new SessionInit(
				name: "GT", handler: FileHandler::class, savePath: $this->tmpDir,
				useTransSid: false, useCookies: true, useOnlyCookies: false,
				sessionClass: CapturingSession::class,
			);
		}
		finally {
			$_POST = $originalPost;
		}
	}

	#[DataProvider("validSessionIds")]
	public function testConstruct_preservesValidSessionId(string $id):void {
		new SessionInit(
			name: "GT", handler: FileHandler::class, savePath: $this->tmpDir,
			useTransSid: false, useCookies: true,
			currentCookieArray: ["GT" => $id], sessionClass: CapturingSession::class,
		);
		self::assertSame($id, CapturingSession::$capturedId);
	}

	/** @return iterable<array{string}> */
	public static function validSessionIds():iterable {
		yield ["abc123sessionid"];
		yield ["ABCxyz012,-"];
		yield [str_repeat("a", 256)];
	}

	public function testConstruct_passesCookieOptionsToSession():void {
		CapturingSession::$capturedConfig = [];

		$sut = new SessionInit(
			name: "GT",
			handler: FileHandler::class,
			savePath: $this->tmpDir,
			useTransSid: false,
			useCookies: true,
			cookieSecure: false,
			cookieSameSite: "Strict",
			currentCookieArray: [],
			sessionClass: CapturingSession::class,
		);

		self::assertInstanceOf(CapturingSession::class, $sut->getSession());
		self::assertFalse(CapturingSession::$capturedConfig["cookie_secure"]);
		self::assertSame("Strict", CapturingSession::$capturedConfig["cookie_samesite"]);
	}
}

class CapturingSession extends Session {
	/** @var array<string, mixed> */
	public static array $capturedConfig = [];
	public static ?string $capturedId = null;

	/** @param array<string, mixed> $config */
	public function __construct(
		SessionHandlerInterface $sessionHandler,
		iterable $config = [],
		?string $id = null,
	) {
		self::$capturedId = $id;
		self::$capturedConfig = is_array($config) ? $config : iterator_to_array($config);
	}
}
