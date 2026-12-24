# Concurrent gateway checks

Three local runs on 2026-12-21 covered 2,304 requests from eight concurrent
clients. All 792 permitted calls returned the expected synthetic owner,
service and operation. MOSAIC blocked all 936 restricted or unknown calls
locally. All 576 catalog requests matched the caller's current permissions.

## Workload

Use an isolated copy with an empty cache and a disposable vault for each
run. The measurements used one snapshot of the 0.2.0 development tree
based on `e80efbe`, with debug disabled in production mode. Nginx 1.28.3
served the gateway and three synthetic OpenAPI services over loopback
HTTPS. The gateway and fixtures had separate PHP-FPM 8.6.1 pools with
eight workers each. The clients and gateway trusted the test certificate.

1. Create eight local accounts named `u0` to `u7`. Assign the first four
   to `reviewers` and the others to `readers`. Allow both groups on
   services `a` and `b`. Restrict `c` to reviewers. Use each service ID as
   its tool prefix. Set discovery to personal scope with interval zero.
2. Use the [credential form](authentication.md#manage-a-personal-credential)
   to store a distinct personal bearer token for each allowed account and
   service pair. Use no other provider. Require the fixture to check the
   token's service and derive the owner from the token. Each token exposes
   two GET operations, `view_<owner>` and `review`. In MOSAIC, select
   `view_*` for all service users and permit `review` only for reviewers.
   Add a 10 ms fixture delay to each specification download and call.
3. Start one client per account together. The Python 3.14 clients used
   persistent HTTPS connections with distinct loopback source addresses.
   The gateway kept its default limit of 120 requests per IP per minute.
   Repeat the sequence below six times per client without pauses or retries.
4. Wait for all eight clients. Atomically replace the YAML to move `u2`
   and `u3` from reviewers to readers. Leave the processes, credentials
   and caches intact. Start all clients together for another six repetitions.

| Request in each repetition | Expected response |
| --- | --- |
| MCP `list` with `search: view_` | Only the caller's view on each permitted service |
| GET `/openapi.json` | Five gateway routes and exactly the permitted operations |
| MCP `call` on `a_view_<owner>` | Caller, service and operation match |
| POST to `/api/tools/b_view_<owner>` | Caller, service and operation match |
| MCP `call` on `b_review` | Reviewers succeed. Readers get `unknown_tool`. |
| POST to `/api/tools/c_view_<owner>` | Reviewers succeed. Readers get HTTP 404. |
| MCP `call` on `a_view_<peer>` | All callers get `unknown_tool`. |
| POST to `/api/tools/b_view_<peer>` | All callers get HTTP 404. |

Pair consecutive accounts for the peer checks, such as `u0` and `u1`.
Send an empty argument object for each operation. Compare upstream counts
by owner, service and route after each batch. Each run produced exactly
264 upstream tool calls and 24 specification downloads. The first search
fetched 20 documents. After the group change, only the two affected owners
fetched new documents for `a` and `b`. Neither contacted `c` again.

## Results

Each run measured 768 requests. Throughput was 291.30, 314.74 and 259.93
requests per second, including expected denials. Use the elapsed time
from the first request to the last response in each batch. Exclude setup
and the configuration change. In each run eight fixture requests started
within a single 10 ms interval.

The table pools client times across the three runs, from sending the
request through reading the response body. P95 uses the nearest rank.
The first search after editing includes all eight accounts.

| Request | Samples | Median (ms) | P95 (ms) |
| --- | ---: | ---: | ---: |
| First search, empty catalog cache | 24 | 175.03 | 195.59 |
| First search after editing groups | 24 | 120.33 | 169.00 |
| Remaining searches | 240 | 18.98 | 31.09 |
| Full OpenAPI document | 288 | 11.86 | 21.36 |
| Permitted MCP call | 396 | 36.87 | 52.63 |
| Permitted direct HTTP call | 396 | 33.03 | 46.36 |
| Rejected MCP call | 468 | 16.97 | 28.52 |
| Rejected direct HTTP call | 468 | 13.02 | 22.91 |

These short runs check isolation and permission changes on one host.
They do not measure sustained capacity, external identity providers,
remote network latency or contention between clients sharing one account.
