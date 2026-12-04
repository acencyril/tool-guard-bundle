<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Tests\App;

use Acencyril\ToolGuardBundle\ToolGuardBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/** An app with #[PolicyCheck] on a tool and TypeSafe as its decider, over a fake HTTP client. */
final class DeciderKernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new ToolGuardBundle()];
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2).'/var/test-decider';
    }

    protected function configureContainer(ContainerConfigurator $c): void
    {
        $c->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false]);
        $c->extension('tool_guard', [
            'approvals_dir' => '%kernel.project_dir%/approvals', 'journal' => '%kernel.project_dir%/journal.jsonl', 'stops_file' => '%kernel.project_dir%/stops.json',
            'decider' => ['typesafe' => ['api_key' => 'ts_test', 'timeout' => 1.5, 'http_client' => FakeTypeSafe::class]],
        ]);
        $s = $c->services()->defaults()->autowire()->autoconfigure();
        $s->set(FakeTypeSafe::class);
        $s->set(GestureTools::class)->public();
    }
}
