# Imported OpenAPI and Swagger inputs

The [import guide](configuration.md#import-an-openapi-service) covers the
connection, the API base URL and the names to use in tool selectors.

## Swagger 2.0

Point an `openapi` connection at a Swagger document. This example downloads
`https://api.example.org/v1/swagger.yml` and sends calls under `/v1` on the
same host. To use a local file, set `specs: asterism/service.yml` and place it
at `config/asterism/service.yml`. Both sources accept JSON or YAML.

```yaml
connections:
  - id: records
    type: openapi
    name: Records
    prefix: rec
    server: https://api.example.org/v1
    specs: /swagger.yml
    permit: [operators]
```

Run `php bin/console asterism:discover records --user=alex --report --dry-run`
with a local user in the permitted group. Review supported names and reasons
for skipped operations before granting access to a service. Omitting `tools`
selects all supported operations for that service.

- The reader recognizes `swagger: "2.0"`. It uses local `#/parameters/...`
  and `#/definitions/...` references. References must stand alone.
- Path and query parameters declare their types directly. For query arrays,
  [Swagger collectionFormat](https://spec.openapis.org/oas/v2.0.html#parameter-object)
  defaults to `csv` (comma-separated). Use `multi` for repeated keys.
  Other array encodings, form data, file uploads and header parameters
  keep an operation out of the callable catalog.
- A single `in: body` parameter supplies the JSON payload schema. Pass its
  value under `body` regardless of the parameter's documentation label.
  A second body, a conflicting argument named `body` or a body on GET
  makes that operation unavailable.
- Check `consumes` for operations with a body and `produces` for responses.
  An operation overrides the document defaults. Empty lists clear them.
  Asterism sends JSON bodies as `application/json` and prefers JSON responses.
  It accepts JSON response subtypes such as `application/vnd.example+json`.
  Unspecified media types allow import. A nonempty response must still
  contain JSON at execution time.
- The gateway publishes its own OpenAPI 3.0.3 document from the authorized
  catalog. It never uses the imported server or authentication settings.

## Query arrays

Use [issue-filters.yaml](examples/issue-filters.yaml) as a local specification.
To try the contract, copy it under `config/asterism/`, set `specs` to
`asterism/issue-filters.yaml` on an OpenAPI connection and select `save_filter`.
Use a test upstream for calls.

Pass a JSON array to MCP `call` or to the direct HTTP action. Keep the
request body under `body`. With the example's `tr` prefix the HTTP request
is `POST /api/tools/tr_save_filter` with these arguments.

```json
{
  "project": 3,
  "tags": ["open", "docs"],
  "flags": [true, false],
  "body": {"limit": 10, "link": "https://docs.example.org/issue"}
}
```

The upstream receives `POST /projects/3/filters?tags=open&tags=docs&flags=true,false`
relative to the API base. Only `limit` and `link` go in the JSON body.
An omitted `status` stays absent even though its schema describes a default.

- OpenAPI 3 query arrays use [OpenAPI form style](https://spec.openapis.org/oas/v3.0.4.html#style-values).
  The default `explode: true` repeats the parameter name. With
  `explode: false`, Asterism percent-encodes each value before joining values
  with literal commas.
- Items must be scalar. Omit an optional array to send no values. Both
  published contracts require at least one item for a supplied query array.
  Empty array handling in JSON bodies stays unchanged.
- Paths still take scalar arguments. Nested query arrays, object parameters,
  cookies and caller-supplied headers are unsupported.

## Schema projection

- Both readers omit `example`, `examples`, `x-example`, `xml` and `externalDocs`
  from schema nodes. Input properties with these names remain available.
  Unsupported constraints still make an operation unavailable.

- `format: uri` requires an absolute URI string. Asterism treats this value
  as data and sends the request to the configured server.
- Asterism translates integer formats into inclusive bounds and keeps
  stricter upstream limits. `int32` allows −2,147,483,648 to 2,147,483,647.
  The validator compares bounds as floating-point values, so `int64` is
  limited to the [exact JSON integer range](https://www.rfc-editor.org/rfc/rfc8259#section-6)
  from −9,007,199,254,740,991 to 9,007,199,254,740,991. Use integer literals
  for bounds on these formats. Empty intersections fail import.
- The importer flattens compatible [`allOf` branches](https://spec.openapis.org/oas/v3.0.4.html#composition-and-inheritance-polymorphism)
  before publishing or validating the contract. A local enum reference can
  carry an outer default or length bound. Open objects can combine disjoint
  properties and required names. Each `allOf` accepts 1 to 16 branches.
  Conflicting keywords, extensions to closed objects, external references,
  `oneOf` and `anyOf` keep the operation out of the callable catalog.

## Offline import checks

Two public definitions were checked with an empty selector list, a permitted
test account and local copies of the files. Both runs used
`asterism:discover --report --dry-run --format=json` with a mock HTTP client.
Neither made calls to the services. The same files and selectors were used
before and after the change.

| Definition | Operations | Imported before projection | Imported after projection |
| --- | ---: | ---: | ---: |
| [authentik 2027.2.0-rc1](https://github.com/goauthentik/authentik/blob/e3adcabb1797e3c59a855262bcaacd797835c425/schema.yml) | 1,212 | 869 | 936 |
| [Swagger Petstore 1.0.27](https://petstore3.swagger.io/api/v3/openapi.json) | 19 | 6 | 11 |

The authentik report initially flagged 60 unsupported parameter types.
The source contained 56 exploded and two comma-separated form arrays.
Other parameters wrapped enum references in `allOf`. Petstore exposed
integer IDs and a repeated tag filter. All previously imported operations
remained available. The remaining exclusions were 277 input schemas,
five request bodies, one path and one parameter across both definitions.

The Petstore endpoint can change. The measured JSON file had SHA-256
`00441c05add60f28da55eb4563d3fb6bbda364ba8eb7b381e2e2c98613005c82`.
Run `php bin/phpunit --filter 'OpenApiInputsTest|OpenApiProjectionTest'`
for the local fixtures, including rejected contracts and serialized requests.

## Swagger import checks

The same offline report used six YAML and six JSON documents outside the
repository. An independent development parser validated each resulting
OpenAPI 3.0.3 document. The number of direct tool paths matched the import
report in each case. The mock client recorded zero requests. The checks
cover discovery and output, without contacting any of the listed APIs.
The SHA-256 prefixes identify the samples if a source changes.

| Swagger 2.0 source | Format | SHA-256 prefix | Imported / total |
| --- | --- | --- | ---: |
| [Semaphore, develop](https://github.com/semaphoreui/semaphore/blob/develop/api-docs.yml) | YAML | `defdc7ef65470fbf` | 170 / 197 |
| [Semaphore, v2.16.14](https://github.com/semaphoreui/semaphore/blob/v2.16.14/api-docs.yml) | YAML | `0f1beb0d5f771715` | 81 / 88 |
| [Transport for London, community definition](https://github.com/mbarclay/tfl-unified-api-swagger/blob/master/tfl-unified-api.swagger.yaml) | YAML | `6149cfa2a5102c5b` | 65 / 71 |
| [Swagger Codegen Petstore](https://github.com/swagger-api/swagger-codegen/blob/master/modules/swagger-codegen/src/test/resources/2_0/petstore.yaml) | YAML | `7f327aa15d88631a` | 17 / 20 |
| [OpenAPI Initiative Petstore](https://github.com/OAI/OpenAPI-Specification/blob/3.0.3/examples/v2.0/yaml/petstore.yaml) | YAML | `9fdb0fc3767861fc` | 3 / 3 |
| [OpenAPI Initiative Uber](https://github.com/OAI/OpenAPI-Specification/blob/3.0.3/examples/v2.0/yaml/uber.yaml) | YAML | `d5e1168897e32110` | 2 / 5 |
| [OpenAPI Initiative expanded Petstore](https://github.com/OAI/OpenAPI-Specification/blob/3.0.3/examples/v2.0/json/petstore-expanded.json) | JSON | `5c44b147cc401deb` | 4 / 4 |
| [NYT Books](https://github.com/NYTimes/public_api_specs/blob/master/books_api/books_api.json) | JSON | `b3e71a669113a362` | 1 / 6 |
| [NYT Top Stories](https://github.com/NYTimes/public_api_specs/blob/master/top_stories/top_stories_v2.json) | JSON | `5d99044174ce5231` | 0 / 1 |
| [Azure Maps Search](https://github.com/Azure/azure-rest-api-specs/blob/main/specification/maps/data-plane/Search/stable/1.0/search.json) | JSON | `0e0c2063abbc860e` | 0 / 21 |
| [Azure Maps Timezone](https://github.com/Azure/azure-rest-api-specs/blob/main/specification/maps/data-plane/Timezone/stable/1.0/timezone.json) | JSON | `111c5410d3c1343a` | 0 / 6 |
| [Azure Maps Geolocation](https://github.com/Azure/azure-rest-api-specs/blob/main/specification/maps/data-plane/Geolocation/stable/1.0/geolocation.json) | JSON | `02b01a4e1f63e3bb` | 0 / 1 |
| **Total** | | | **343 / 423** |

The 80 exclusions covered 36 input schemas, 21 references, 12 parameters,
six paths, three parameter types and two response media types. Examples
include external references, custom headers and placeholders within a path
segment. All eight project task operations in the Semaphore development
sample passed import. A raw text response would still fail JSON decoding.

Run `php bin/phpunit --filter 'Swagger|ImportedNames|OpenApiProjection'`
for the synthetic regression tests. They do not download external documents.
