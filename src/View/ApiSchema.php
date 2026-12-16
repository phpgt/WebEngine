<?php
namespace GT\WebEngine\View;

use GT\Http\Request;
use GT\Input\Input;
use GT\Json\JSONDecodeException;
use GT\Json\JSONKvpObject;
use GT\Json\JSONObject;
use GT\Json\JSONObjectBuilder;
use GT\Json\JSONPrimitive\JSONArrayPrimitive;
use GT\Json\JSONPrimitive\JSONPrimitive;
use GT\Json\Schema\ValidationError;
use GT\Json\Schema\Validator;
use GT\Routing\Assembly;
use GT\Routing\Path\FileMatch\MagicFileMatch;
use Throwable;

/** A request-scoped contract selected from the matched endpoint's sibling file. */
class ApiSchema {
	private ?string $file = null;
	private ?JSONKvpObject $document = null;

	public function __construct(Assembly $logicAssembly, string $extensions, bool $required) {
		$endpoint = $this->endpoint($logicAssembly);
		foreach(array_filter(array_map(trim(...), explode(",", $extensions))) as $extension) {
			$candidate = "$endpoint." . ltrim($extension, ".");
			if($endpoint !== null && is_file($candidate)) {
				$this->file = realpath($candidate) ?: $candidate;
				break;
			}
		}
		if($this->file === null) {
			if($required) {
				throw new ApiSchemaException("api-schema-required", "This endpoint requires an API schema.", 500);
			}
			return;
		}
		$this->loadDocument();
	}

	private function endpoint(Assembly $assembly):?string {
		foreach(array_reverse(iterator_to_array(clone $assembly)) as $file) {
			$name = pathinfo($file, PATHINFO_FILENAME);
			if(str_ends_with($file, ".php") && !in_array($name, MagicFileMatch::MAGIC_FILENAME_ARRAY, true)) {
				return substr($file, 0, -4);
			}
		}
		return null;
	}

	private function loadDocument():void {
		try {
			$builder = new JSONObjectBuilder();
			$document = $builder->fromFile($this->file);
			if(!$document instanceof JSONKvpObject) {
				throw $this->invalidSchema();
			}

			$document = $builder->fromObject($document->asObject(), JSONKvpObject::class);
			assert($document instanceof JSONKvpObject);

			if($document->getObject("definitions") === null) {
				throw $this->invalidSchema();
			}

			$metaSchema = $builder->fromAssociativeArray([
				"\$ref" => $document->getString("\$schema") ?? "http://json-schema.org/draft-07/schema#",
			]);
			$result = (new Validator($metaSchema))->validate($document);

			if($result instanceof ValidationError) {
				throw new ApiSchemaException(
					"api-schema-invalid", "The endpoint API schema is invalid.", 500, $result->getErrorList(),
				);
			}

			$this->document = $document;
		}
		catch(ApiSchemaException $exception) {
			throw $exception;
		}
		catch(Throwable $exception) {
			throw $this->invalidSchema($exception);
		}
	}

	public function validateRequest(Request $request, Input $input):void {
		$definition = $this->definition("request", $request->getMethod());
		if($definition === null) {
			return;
		}

		$headers = [];
		foreach($request->getHeaders() as $name => $values) {
			$headers[strtolower($name)] = implode(", ", $values);
		}

		$builder = new JSONObjectBuilder();
		$body = $this->requestBody($request, $input);

		$payload = (new JSONKvpObject())
			->with("query", $builder->fromJsonDecoded((object)$input->getAll(Input::DATA_QUERYSTRING)->asArray()))
			->with("body", $body instanceof JSONPrimitive ? $body->getPrimitiveValue() : $body)
			->with("headers", $builder->fromJsonDecoded((object)$headers));

		$this->validate($definition, $payload, "request");
	}

	private function requestBody(Request $request, Input $input):JSONObject {
		$builder = new JSONObjectBuilder();
		$contentType = strtolower(trim(explode(";", $request->getHeaderLine("Content-Type"))[0]));

		if($contentType !== "application/json" && !str_ends_with($contentType, "+json")) {
			return $builder->fromJsonDecoded((object)$input->getAll(Input::DATA_BODY)->asArray());
		}

		$stream = $input->getStream();
		$position = $stream->tell();

		try {
			$stream->rewind();
			$body = $stream->getContents();
			$payload = $body === "" ? new JSONKvpObject() : $builder->fromJsonString($body);
			// The current builder represents empty arrays as objects; retain their JSON type.
			if($payload instanceof JSONKvpObject && str_starts_with(ltrim($body), "[")) {
				return (new JSONArrayPrimitive())->withPrimitiveValue([]);
			}
			return $payload;
		}
		catch(JSONDecodeException) {
			throw new ApiSchemaException(
				"api-schema-request-invalid",
				"Request does not match API schema.",
				400,
				["/body" => "Invalid JSON request body"],
			);
		}
		finally {
			$stream->seek($position);
		}
	}

	public function validateResponse(string $method, string $json, int $status):void {
		$definition = $status >= 400 && $this->hasDefinition("response-error")
			? "response-error"
			: $this->definition("response", $method);

		if($definition === null) {
			return;
		}

		try {
			$payload = (new JSONObjectBuilder())->fromJsonString($json);
		}
		catch(Throwable) {
			throw new ApiSchemaException("api-schema-response-invalid", "Response does not match API schema.", 500);
		}

		$this->validate($definition, $payload, "response");
	}

	private function definition(string $direction, string $method):?string {
		$methodName = "$direction-" . strtolower($method);

		if($this->hasDefinition($methodName)) {
			return $methodName;
		}

		return $this->hasDefinition($direction) ? $direction : null;
	}

	private function hasDefinition(string $name):bool {
		return $this->document?->getObject("definitions")?->contains($name) ?? false;
	}

	private function validate(string $definition, JSONObject $payload, string $direction):void {
		// PHP.GT/Json accepts object schemas; handle a selected boolean false explicitly.
		if($this->document?->getObject("definitions")?->get($definition) === false) {
			throw $this->mismatch($direction, ["/" => "Value is not allowed by this schema"]);
		}
		try {
			$schema = (new JSONObjectBuilder())->fromAssociativeArray([
				"\$ref" => "file://" . $this->file . "#/definitions/$definition",
			]);
			$result = (new Validator($schema))->validate($payload);
		}
		catch(Throwable $exception) {
			throw $this->invalidSchema($exception);
		}

		if($result instanceof ValidationError) {
			throw $this->mismatch($direction, $result->getErrorList());
		}
	}

	/** @param array<string, string> $errors */
	private function mismatch(string $direction, array $errors):ApiSchemaException {
		return new ApiSchemaException(
			"api-schema-$direction-invalid",
			ucfirst($direction) . " does not match API schema.",
			$direction === "request" ? 400 : 500,
			$errors,
		);
	}

	private function invalidSchema(?Throwable $previous = null):ApiSchemaException {
		return new ApiSchemaException(
			"api-schema-invalid",
			"The endpoint API schema is invalid.",
			500,
			cause: $previous,
		);
	}
}
