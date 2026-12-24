<?php

declare(strict_types=1);

namespace Phoenixpev\Anagnosis\Pipeline;

use Illuminate\Container\Container as ActiveContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Pipeline\Pipeline;
use Phoenixpev\Anagnosis\Contracts\PostProcessStage;
use Phoenixpev\Anagnosis\Data\OcrPageResult;

/**
 * Executes ordered PostProcessStage chains via Laravel's Pipeline.
 *
 * @api
 */
final class PostProcessPipeline
{
    private readonly ?Container $container;

    public function __construct(
        ?Container $container = null,
    ) {
        $this->container = ($container === null || $container === ActiveContainer::getInstance()) ? null : $container;
    }

    /**
     * @param  list<PostProcessStage|class-string<PostProcessStage>>|null  $stages
     */
    public function process(OcrPageResult $page, ?array $stages = null): OcrPageResult
    {
        $resolvedStages = $stages ?? $this->resolveConfiguredStages();

        if ($resolvedStages === []) {
            return $page;
        }

        $pipeline = new Pipeline($this->container ?? ActiveContainer::getInstance());

        /** @var OcrPageResult $result */
        $result = $pipeline
            ->send($page)
            ->through($resolvedStages)
            ->thenReturn();

        return $result;
    }

    /**
     * @return list<PostProcessStage|class-string<PostProcessStage>>
     */
    private function resolveConfiguredStages(): array
    {
        if (! function_exists('config')) {
            return [];
        }

        $configured = config('ocr.pipeline.post_processors', []);
        if (! is_array($configured)) {
            return [];
        }

        $stages = [];
        foreach ($configured as $stage) {
            if ($stage instanceof PostProcessStage || (is_string($stage) && is_a($stage, PostProcessStage::class, true))) {
                $stages[] = $stage;
            }
        }

        return $stages;
    }
}
