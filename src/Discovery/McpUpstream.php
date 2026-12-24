<?php

declare(strict_types=1);

namespace App\Discovery;

use App\Catalog\Connection;
use App\Catalog\Entry;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use App\Logging\UpstreamClient;
use App\Version;
use Mcp\Client\Client;
use Mcp\Client\Exception\AuthorizationException;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Client\Transport\ReconnectPolicy;
use Mcp\Schema\Enum\ProtocolVersion;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * One bounded SDK connection per discovery or call. No client headers are forwarded.
 *
 * @phpstan-import-type Listing from RemoteTools
 */
final readonly class McpUpstream
{
    public function __construct(
        #[Autowire(service: UpstreamClient::class)] private HttpClientInterface $http,
    ) {
    }

    /** @return Listing Fetch all pages before allowing publication of the snapshot. */
    public function discover(Connection $service, ?Deadline $deadline = null): array
    {
        return $this->connected($service, function (Client $client) use ($service, $deadline) {
            $cursor = null;
            $catalog = new RemoteTools();
            $seen = [];
            $end = hrtime(true) + 10_000_000_000;
            do {
                $deadline?->remaining();
                $page = $client->listTools($cursor);
                foreach ($page->tools as $tool) {
                    $catalog->add($tool, $service->secrets());
                }
                $cursor = $page->nextCursor;
                if (null === $cursor) {
                    break;
                }
                if (isset($seen[$cursor]) || count($seen) >= 100 || hrtime(true) > $end) {
                    throw new ToolFailure('discovery_limit', 503);
                }
                $seen[$cursor] = true;
            } while (true);

            return $catalog->sorted();
        }, $deadline);
    }

    /**
     * Send the original remote name once. Never expose a raw protocol error.
     *
     * @return array{result: mixed}
     */
    public function execute(Entry $entry, \stdClass $input, ?Deadline $deadline = null): array
    {
        return $this->connected($entry->service, function (Client $client) use ($entry, $input, $deadline) {
            $response = $client->callTool(
                $entry->operation->upstreamName,
                (array) $input,
                timeoutSeconds: $deadline?->remaining()
            );
            if ($response->isError) {
                throw new ToolFailure('upstream_rejected', 502);
            }
            $result = $response->hasStructuredContent() ? $response->structuredContent : $response->content;

            return $entry->service->response($result);
        }, $deadline);
    }

    /**
     * Use handshake-era Streamable HTTP for upstream interoperability.
     *
     * @template T of array<array-key, mixed>
     * @param callable(Client): T $action
     * @return T
     */
    private function connected(Connection $service, callable $action, ?Deadline $deadline): array
    {
        $deadline?->remaining();
        $client = Client::builder()->setClientInfo('Asterism', Version::current())
            ->setProtocolVersion(ProtocolVersion::V2025_11_25)
            ->setMaxRetries(0)->setInitTimeout(5)->setRequestTimeout(10)->build();
        $http = new McpHttpClient($this->http, $deadline, $service);
        $transport = new HttpTransport(
            $service->server,
            headers: $service->headers(),
            httpClient: new Psr18Client($http),
            reconnectPolicy: new ReconnectPolicy(maxAttempts: 0),
            maxSseBufferBytes: 1_048_576,
            maxResponseBodyBytes: 1_048_576,
        );
        try {
            $client->connect($transport);

            return $action($client);
        } catch (ToolFailure $error) {
            throw $error;
        } catch (\Exception $error) {
            // The SDK can wrap an authorization refusal during initialization.
            do {
                if ($error instanceof ToolFailure) {
                    throw $error;
                }
                if ($error instanceof AuthorizationException) {
                    throw new ToolFailure('upstream_failure', 502, accessDenied: true);
                }
            } while ($error = $error->getPrevious());

            throw new ToolFailure('upstream_failure', 502);
        } finally {
            $client->disconnect();
        }
    }
}
