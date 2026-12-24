<?php

declare(strict_types=1);

namespace App\Discovery\OpenApi;

use App\Catalog\Connection;
use App\Catalog\OpenApiSource;
use App\Discovery\RemoteTools;
use App\Gateway\Deadline;
use App\Gateway\ToolFailure;
use App\Logging\UpstreamClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Read local specifications or fetch from the same API base used for execution.
 *
 * @phpstan-import-type Listing from RemoteTools
 */
final readonly class OpenApiUpstream
{
    public function __construct(
        #[Autowire(service: UpstreamClient::class)] private HttpClientInterface $http,
        private Importer $importer = new Importer(),
    ) {
    }

    /** @return Listing Load a complete snapshot. Only remote specifications need a request. */
    public function discover(Connection $service, ?Deadline $deadline = null): array
    {
        $contents = $service->openApi->contents ?? $this->download($service, $deadline);

        return $this->importer->parse($contents, $service->secrets());
    }

    /** Limit decompressed bytes and refuse redirects before reading the response body. */
    private function download(Connection $service, ?Deadline $deadline): string
    {
        $options = [
            'max_redirects' => 0, 'timeout' => 5,
            'max_duration' => $deadline?->remaining() ?? 10, 'buffer' => false,
        ];
        $options['headers'] = $service->headers();
        try {
            $url = rtrim($service->server, '/') . $service->openApi->location;
            $response = $this->http->request('GET', $url, $options);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                $response->cancel();
                throw $service->rejection($status, 'specification_unavailable', 503);
            }
            $contents = '';
            foreach ($this->http->stream($response) as $chunk) {
                $contents .= $chunk->getContent();
                if (strlen($contents) > OpenApiSource::MAX_BYTES) {
                    $response->cancel();
                    throw new ToolFailure('specification_too_large', 503);
                }
            }

            return $contents;
        } catch (ExceptionInterface) {
            throw new ToolFailure('specification_unavailable', 503);
        }
    }
}
