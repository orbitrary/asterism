<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Update\UpdateCheck;
use App\Update\UpdateNotice;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Verify the schema 1 response for a specific Asterism build and release channel. */
final class UpdateCheckTest extends TestCase
{
    /** The first returned release follows the installed version. Keep the whole changelog in feed order. */
    public function testCombinedNotes(): void
    {
        $check = UpdateCheck::forBuild('0.1.3-dev', 'dev');
        $notes = "### 0.1.7\n\n- Latest\n\n### 0.1.4\n\n- Earlier";
        $url = 'https://www.example.org/asterism/download';
        $json = self::document([
            'dev' => ['version' => '0.1.7', 'from_version' => '0.1.4', 'changelog' => $notes, 'download' => $url],
            'beta' => ['version' => '1.0.0', 'changelog' => 'Other channel'],
        ]);

        self::assertSame('Asterism__v0.1.3-dev', $check->parameter());
        self::assertEquals(new UpdateNotice('0.1.7', $notes, $url), $check->parse($json, 200));
    }

    /** The channel controls eligibility. Build suffixes never identify distinct numeric releases. */
    #[TestWith(['0.1.8', 'stable', 'Asterism__v0.1.8'])]
    #[TestWith(['0.1.8', 'dev', 'Asterism__v0.1.8-dev'])]
    #[TestWith(['0.1.8-dev', 'stable', 'Asterism__v0.1.8'])]
    #[TestWith(['0.1.8-dev', 'beta', 'Asterism__v0.1.8-beta'])]
    #[TestWith(['0.1.8', 'prod', 'Asterism__v0.1.8-prod'])]
    #[TestWith(['0.1.8-rc1', 'rc1', 'Asterism__v0.1.8-rc1'])]
    public function testChannel(string $installed, string $channel, string $parameter): void
    {
        $check = UpdateCheck::forBuild($installed, $channel);
        self::assertSame($parameter, $check->parameter());
        self::assertNull($check->parse(self::document([$channel => ['version' => '0.1.8']]), 200));
        self::assertNull($check->parse(self::document([$channel => ['version' => '0.1.7']]), 200));
        self::assertSame('0.1.10', $check->parse(self::document([$channel => ['version' => '0.1.10']]), 200)->version);
    }

    /** The default query omits the suffix and still reads only the stable result. */
    #[TestWith([null])]
    #[TestWith([''])]
    public function testDefaultChannel(?string $channel): void
    {
        $check = UpdateCheck::forBuild('0.1.4-dev', $channel);
        $json = self::document(['dev' => ['version' => '0.1.8'], 'stable' => ['version' => '0.1.7']]);

        self::assertSame('Asterism__v0.1.4', $check->parameter());
        self::assertSame('0.1.7', $check->parse($json, 200)->version);
    }

    /** An absent release, inactive project or missing channel clears any previously displayed notice. */
    public function testNoUpdate(): void
    {
        $check = UpdateCheck::forBuild('0.1.8-dev', 'dev');
        self::assertNull($check->parse('{"schema":1,"projects":{}}', 200));
        self::assertNull($check->parse('{"schema":1,"projects":{},"error":"unknown_channel"}', 404));
        self::assertNull($check->parse(self::document(['dev' => ['version' => '1.0.0']], false), 200));
        self::assertNull($check->parse(self::document(['beta' => ['version' => '1.0.0']]), 200));
    }

    /** Catalogs can use different record IDs. A check must identify just one Asterism record. */
    public function testProjectIdentity(): void
    {
        $check = UpdateCheck::forBuild('0.1.0', 'dev');
        $project = ['project' => 'Asterism', 'active' => true, 'latest' => ['dev' => ['version' => '1.0.0']]];
        $feed = ['schema' => 1, 'projects' => ['another-id' => $project]];
        self::assertSame('1.0.0', $check->parse(json_encode($feed, JSON_THROW_ON_ERROR), 200)?->version);

        $feed['projects']['duplicate'] = $project;
        $this->expectException(\UnexpectedValueException::class);
        $check->parse(json_encode($feed, JSON_THROW_ON_ERROR), 200);
    }

    /** Reject active content and credentials without losing the changelog. */
    #[TestWith([null])]
    #[TestWith(['javascript:alert(1)'])]
    #[TestWith(['https://secret@site.example.org/'])]
    #[TestWith(['https://site.example.org/"><script>'])]
    public function testIgnoreUnsafeDownload(?string $url): void
    {
        $json = self::document(['dev' => ['version' => '1.0.0', 'download' => $url, 'changelog' => 'Notes']]);
        $update = UpdateCheck::forBuild('0.1.8-dev', 'dev')->parse($json, 200);
        self::assertEquals(new UpdateNotice('1.0.0', 'Notes', null), $update);
    }

    /** A project may share a landing page or provide a more specific target per channel. */
    public function testDownloadFallback(): void
    {
        $json = self::document([
            'dev' => ['version' => '1.0.0', 'download' => 'https://docs.example.org/preview'],
            'stable' => ['version' => '1.0.0'],
        ], download: 'https://docs.example.org/download');

        $preview = UpdateCheck::forBuild('0.1.8-dev', 'dev')->parse($json, 200);
        $stable = UpdateCheck::forBuild('0.1.8', 'stable')->parse($json, 200);
        self::assertSame('https://docs.example.org/preview', $preview->download);
        self::assertSame('https://docs.example.org/download', $stable->download);
    }

    /** A malformed release must not replace a known good snapshot. */
    #[TestWith([['version' => '0.1.10-dev']])]
    #[TestWith([['version' => '0.1.10', 'changelog' => ['wrong']]])]
    #[TestWith([['version' => 42]])]
    #[TestWith([null])]
    public function testMalformedRelease(mixed $release): void
    {
        $this->expectException(\UnexpectedValueException::class);
        UpdateCheck::forBuild('0.1.8-dev', 'dev')->parse(self::document(['dev' => $release]), 200);
    }

    /**
     * No version list, release IDs or timestamps are needed in the response.
     *
     * @param array<string, mixed> $latest Channel entries include deliberately malformed releases.
     */
    private static function document(array $latest, bool $active = true, ?string $download = null): string
    {
        $project = ['project' => 'Asterism', 'active' => $active, 'latest' => $latest, 'download' => $download];

        return json_encode(
            ['schema' => 1, 'projects' => ['release-project' => $project]],
            JSON_THROW_ON_ERROR
        );
    }
}
