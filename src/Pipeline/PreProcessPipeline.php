<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline;

use Illuminate\Container\Container as ActiveContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Pipeline\Pipeline;
use Phoenixpev\Anagnosis\Contracts\PreProcessStage;
use Phoenixpev\Anagnosis\Data\PageImageContext;
use Phoenixpev\Anagnosis\Pipeline\Profiles\ProfileRegistry;

/**
 * Executes ordered PreProcessStage chains via Laravel's Pipeline.
 *
 * @api
 */
final class PreProcessPipeline
{
    private readonly ?Container $container;

    public function __construct(
        ?Container $container = null,
        private readonly ProfileRegistry $profiles = new ProfileRegistry,
    ) {
        $this->container = ($container === null || $container === ActiveContainer::getInstance()) ? null : $container;
    }

    /**
     * @param  list<PreProcessStage|class-string<PreProcessStage>>|null  $stages
     */
    public function process(PageImageContext $context, ?array $stages = null): PageImageContext
    {
        $resolvedStages = $stages ?? $this->resolveConfiguredStages($context);

        if ($resolvedStages === []) {
            return $context;
        }

        $pipeline = new Pipeline($this->container ?? ActiveContainer::getInstance());

        /** @var PageImageContext $result */
        $result = $pipeline
            ->send($context)
            ->through($resolvedStages)
            ->thenReturn();

        return $result;
    }

    /**
     * @return list<PreProcessStage|class-string<PreProcessStage>>
     */
    private function resolveConfiguredStages(PageImageContext $context): array
    {
        /** @var list<PreProcessStage|class-string<PreProcessStage>> $stages */
        $stages = $this->profiles->resolveStages($context->profile, $context->overrides);

        if (function_exists('config')) {
            $extra = config('ocr.pipeline.pre_processors', []);
            if (is_array($extra)) {
                foreach ($extra as $stage) {
                    if ($stage instanceof PreProcessStage || (is_string($stage) && is_a($stage, PreProcessStage::class, true))) {
                        $stages[] = $stage;
                    }
                }
            }
        }

        return $stages;
    }
}
