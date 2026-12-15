# Automatic API schema validation

WebEngine validates a JSON API endpoint when a sibling schema file exists.
For example, `api/users.php` can have `api/users.schema.json`. Index and dynamic
routes use the matched handler's filename: `api/users/index.schema.json` and
`api/users/@id.schema.json`. Shared `_common.php` files do not determine which
schema is selected. HTML routes are unaffected.

## Configuration

```ini
[view]
api_schema_required=false
api_schema_extension=json,schema.json,jsonschema
```

With the default settings, existing endpoints without a schema behave as before.
Set `api_schema_required=true` to fail JSON API endpoints that have no schema.
This requires a schema document, not a definition for every method or direction.
Unknown routes still return 404.

`api_schema_extension` is a comma-separated list of suffixes, checked in order.
The first existing file wins. For `api/users.php`, the defaults try
`api/users.json`, `api/users.schema.json`, then `api/users.jsonschema`.
You can choose another order or add your own suffixes. A malformed first match
is an error; it does not fall through to the next file.

## Schema document

Use a JSON Schema document with named schemas under `definitions`. Draft 7 is
the default when `$schema` is omitted and is recommended for the bundled
PHP.Gt/Json validator. Other dialects depend on the installed validator's support;
an unavailable meta-schema produces `api-schema-invalid`. This feature does not
add dialect support to PHP.Gt/Json.

```json
{
  "$schema": "http://json-schema.org/draft-07/schema#",
  "definitions": {
    "request-post": {
      "type": "object",
      "properties": {
        "body": {
          "type": "object",
          "properties": {
            "name": { "type": "string", "minLength": 1 }
          },
          "required": ["name"],
          "additionalProperties": false
        }
      }
    },
    "response": {
      "type": "object",
      "properties": {
        "name": { "type": "string" }
      },
      "required": ["name"],
      "additionalProperties": false
    },
    "response-error": {
      "type": "object",
      "properties": {
        "error": { "type": "string" }
      },
      "required": ["error"]
    }
  }
}
```

For each direction, WebEngine prefers the lowercase method-specific name, then
falls back to the generic name:

| Direction | GET | POST | Other methods |
| --- | --- | --- | --- |
| Request | `request-get`, then `request` | `request-post`, then `request` | `request-<method>`, then `request` |
| Response | `response-get`, then `response` | `response-post`, then `response` | `response-<method>`, then `response` |

The method-specific definition replaces the generic definition. Use `$ref` or
`allOf` explicitly when you want shared constraints. Request and response
selection are independent, so different requests can share one response schema.
A missing definition skips validation for that direction. Definitions do not
restrict HTTP methods; endpoint logic or routing still decides which methods
are allowed. The selection rule works for any method the HTTP layer accepts.

For an endpoint response with HTTP status 400 or above, `response-error` takes
precedence when present. Otherwise the usual method-specific/generic response
selection applies, including to errors. This also applies to
`JSONDocument::error()`, which is validated before its early response is sent.

The document root is a bundle, not a payload schema. Only the selected definition
is applied. Local and relative external `$ref` values resolve from the original
schema file, so shared payload schemas can live in another directory. Meta-schema
validation checks the document before endpoint logic runs. References are
resolved by PHP.Gt/Json when the selected definition is used.

## Request data

Request definitions validate this normalized object:

```json
{
  "query": { "page": "1" },
  "body": { "name": "Alice" },
  "headers": {
    "content-type": "application/x-www-form-urlencoded",
    "authorization": "Bearer example-token"
  }
}
```

- `query` contains URL parameters. Values retain their parsed PHP input types,
  normally strings or arrays of strings.
- `body` contains parsed form fields for form submissions. For
  `application/json` or a media type ending in `+json`, it contains the decoded
  JSON value, preserving numbers, booleans, arrays and null. An absent body is
  an empty object. Other raw body formats and uploaded file contents are not
  included; only their parsed form fields, if any, appear here.
- `headers` contains lowercase names and string values. Multiple values are
  joined with `, `.

Absent query parameters, form bodies and headers are represented by `{}`.
Reading a JSON body for validation restores the stream's position so logic can
still read it. This does not populate form fields from JSON: logic should use
`Input::getBodyJson()` or the body stream for JSON requests.

Validation runs before all endpoint lifecycle functions and shared logic.
Authentication, authorization, resource ownership and business rules remain
application responsibilities. Response validation happens after normal logic
and before the JSON document is streamed; it cannot roll back writes made by
endpoint logic.

## Failure responses

Schema failures return `Content-Type: application/json` with stable codes:

| HTTP status | `code` | Meaning |
| --- | --- | --- |
| 400 | `api-schema-request-invalid` | Request payload mismatch or malformed JSON body. Logic does not run. |
| 500 | `api-schema-response-invalid` | Endpoint output does not match the selected response schema or is not valid JSON. Invalid output is not streamed. |
| 500 | `api-schema-required` | A schema is required but no configured sibling exists. Logic does not run. |
| 500 | `api-schema-invalid` | The schema document is malformed, fails meta-schema validation, lacks an object of `definitions`, or its selected references cannot be resolved. |

For example, a missing `name` body field returns:

```json
{
  "error": "Request does not match API schema.",
  "code": "api-schema-request-invalid",
  "errors": {
    "/body/name": "The property name is required"
  }
}
```

`errors` maps JSON Pointer paths to validation messages; clients should rely on
the code and paths rather than the validator's human-readable wording. These
messages describe schema constraints; request values and the full schema are not
included. Server failures expose only `error` and `code`; diagnostics are logged
on the server. The error envelope is the same in development and production.

Framework-generated schema failures bypass endpoint response schemas and custom
error pages, preventing recursive validation failures. Endpoint-generated error
responses still use the response-selection rules above. Existing non-schema
exception handling is unchanged.
