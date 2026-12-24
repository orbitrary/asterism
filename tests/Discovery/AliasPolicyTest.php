<?php

declare(strict_types=1);

namespace App\Tests\Discovery;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\DiscoveryOptions;
use App\Configuration\InvalidConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** Alias grants cannot override a restriction on the selected upstream target or service. */
final class AliasPolicyTest extends TestCase
{
    /** Use the request's lookup policy both before and after the raw listing is available. */
    #[DataProvider('rules')]
    public function testAliasDecisions(string $service, string $target, string $alias, Decision $expected): void
    {
        $principal = new Principal('alex', 'alex', ['team', 'staff']);
        $servicePolicy = Policy::fromConfig((object) Yaml::parse($service));
        foreach (['name: create_issue', "match: 'create_*'", "match: '*'"] as $selector) {
            $options = $this->options(<<<YAML
                - {name: weekly, alias_of: create_issue, description: Review, $alias}
                - { $selector, $target }
                YAML);
            $rule = $options->select('weekly');
            self::assertNotNull($rule);
            self::assertSame($rule, $options->declared('weekly'));
            self::assertSame($rule, $options->selectedNames('create_issue')['weekly']);
            self::assertSame($expected, $servicePolicy->decide($principal, Decision::Deny, $rule));
        }
    }

    /** @return iterable<string, array{string, string, string, Decision}> */
    public static function rules(): iterable
    {
        $allow = 'permit: [team]';
        $deny = 'deny: [staff]';
        $hidden = 'policy: hidden';
        $hold = 'state: hold';
        $confirm = 'state: confirm';
        yield 'target confirmation' => ['{}', "$allow, $confirm", $allow, Decision::Confirm];
        yield 'service confirmation' => ['{state: confirm}', $allow, $allow, Decision::Confirm];
        yield 'alias confirmation' => ['{}', $allow, "$allow, $confirm", Decision::Confirm];
        yield 'target confirm fallback' => ['{}', 'policy: confirm', $allow, Decision::Confirm];
        yield 'held alias with target confirmation' => ['{}', "$allow, $confirm", $hold, Decision::Hold];
        yield 'held target with alias confirmation' => ['{}', "$allow, $hold", $confirm, Decision::Hold];
        yield 'denied alias with target confirmation' => ['{}', "$allow, $confirm", $deny, Decision::Deny];
        yield 'target hidden with alias confirmation' => ['{}', $hidden, $confirm, Decision::Hidden];
        yield 'all groups match' => ['{permit: [staff]}', $allow, $allow, Decision::Permit];
        yield 'inherit target' => ['{}', $allow, 'policy: inherit', Decision::Permit];
        yield 'service deny' => ['{deny: [staff]}', $allow, $allow, Decision::Deny];
        yield 'target deny' => ['{}', $deny, $allow, Decision::Deny];
        yield 'target default deny' => ['{}', 'policy: inherit', $allow, Decision::Deny];
        yield 'target missing grant' => ['{}', 'permit: [admins]', $allow, Decision::Deny];
        yield 'alias deny' => ['{}', $allow, $deny, Decision::Deny];
        yield 'alias missing grant' => ['{}', $allow, 'permit: [admins]', Decision::Deny];
        yield 'target hidden' => ['{}', $hidden, $allow, Decision::Hidden];
        yield 'alias hidden' => ['{}', $deny, $hidden, Decision::Hidden];
        yield 'target hold' => ['{}', "$allow, $hold", $allow, Decision::Hold];
        yield 'target fallback hold' => ['{}', 'policy: hold', $allow, Decision::Hold];
        yield 'alias hold' => ['{}', $allow, $hold, Decision::Hold];
        yield 'service hold' => ['{state: hold}', $allow, $allow, Decision::Hold];
    }

    /** Reject invalid graphs before discovery, independently of declaration order. */
    #[TestWith(['{name: create_issue, alias_of: weekly, description: Cycle}'])]
    #[TestWith(['{name: create_issue, alias_of: another, description: Chain}'])]
    #[TestWith(['{name: another, alias_of: weekly, description: Indirect}'])]
    #[TestWith(['{name: weekly}'])]
    #[TestWith(['{name: weekly, alias_of: another, description: Duplicate}'])]
    #[TestWith(['{name: create_issue, fixed: {project: internal}}'])]
    #[TestWith(["{match: 'create_*'}\n- {name: create_issue}"])]
    public function testInvalidTarget(string $rule): void
    {
        $this->expectException(InvalidConfiguration::class);
        $this->options("- {name: weekly, alias_of: create_issue, description: Review}\n- $rule");
    }

    /** Map standalone selector rows like a validated YAML configuration. */
    private function options(string $rules): DiscoveryOptions
    {
        return DiscoveryOptions::fromConfig((object) [
            'id' => 'tracker',
            'tools' => Yaml::parse($rules, Yaml::PARSE_OBJECT_FOR_MAP),
        ]);
    }
}
