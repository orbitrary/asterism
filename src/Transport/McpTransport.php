<?php

declare(strict_types=1);

namespace App\Transport;

use App\Catalog\Catalog;
use App\Gateway\Definitions;
use App\Gateway\Gateway;
use App\Version;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Opis\JsonSchema\CompliantValidator;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Serve Streamable HTTP through the SDK without server-side MCP sessions. */
final readonly class McpTransport
{
    public function __construct(private Gateway $gateway)
    {
    }

    /** Accept local development hosts and the explicitly configured deployment host. */
    public function respond(Request $request, Catalog $catalog): Response
    {
        // Schema defaults are documentation. Only explicit inputs may enter workflows.
        $builder = Server::builder()
            ->setServerInfo('Asterism', Version::current())
            ->setSchemaValidator(new SchemaValidator(new CompliantValidator()));
        foreach (Definitions::all($catalog) as $tool) {
            $builder->add($tool, new McpHandler($this->gateway, $catalog, $tool->name));
        }
        foreach (Definitions::published($catalog) as $tool) {
            $builder->add($tool, new McpHandler($this->gateway, $catalog, 'call', $tool->name));
        }

        $psr = (new PsrHttpFactory())->createRequest($request)->withoutHeader('Authorization');
        $hosts = ['127.0.0.1', 'localhost', '[::1]'];
        if (null !== $origin = $catalog->publicOrigin()) {
            $hosts[] = parse_url($origin, PHP_URL_HOST);
        }
        $transport = new StreamableHttpTransport($psr, middleware: [
            new DnsRebindingProtectionMiddleware(allowedHosts: $hosts),
        ], maxBodyBytes: 262144);

        return (new HttpFoundationFactory())->createResponse($builder->build()->run($transport));
    }
}
