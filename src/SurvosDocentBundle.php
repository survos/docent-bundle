<?php

declare(strict_types=1);

namespace Survos\DocentBundle;

use Survos\AiWorkflowBundle\Task\AbstractPromptTask;
use Survos\DocentBundle\Narration\NarrateStopTask;
use Survos\DocentBundle\Playback\StoryPlayback;
use Survos\DocentBundle\Timeline\StoryTimeline;
use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Survos\OtioBundle\SurvosOtioBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

#[RequiredBundle(SurvosKitBundle::class)]
#[RequiredBundle(SurvosOtioBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosDocentBundle extends AbstractSurvosBundle
{
    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $services->set(StoryTimeline::class)->autowire()->autoconfigure()->public();
        $services->set(StoryPlayback::class)->autowire()->autoconfigure()->public();

        // Text to narration needs survos/ai-workflow-bundle (and an ai.agent.narration agent);
        // apps that only play stories do without it.
        if (class_exists(AbstractPromptTask::class)) {
            $services->set(NarrateStopTask::class)->autowire()->autoconfigure()->public();
        }
    }
}
