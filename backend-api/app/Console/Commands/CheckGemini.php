<?php

namespace App\Console\Commands;

use App\Services\Ai\AiException;
use App\Services\Ai\AiManager;
use App\Services\Ai\Providers\GeminiProvider;
use Illuminate\Console\Command;

final class CheckGemini extends Command
{
    protected $signature = 'ai:check-gemini';
    protected $description = 'Check Gemini model access without sending client data or generating content';

    public function handle(AiManager $manager): int
    {
        try {
            $provider = $manager->provider('gemini');
            if (!$provider instanceof GeminiProvider) {
                $this->error('This Gemini adapter does not support the model check.');
                return self::FAILURE;
            }
            $model = $provider->checkModel();
            $this->info("Gemini model accessible: {$model}. generateContent is listed.");
            if ($manager->adsProvider() !== 'gemini') {
                $this->warn('Ads currently resolve to a different provider or have no default.');
            }
            $this->line('Metadata only. Generation quota and billing were not tested.');
            return self::SUCCESS;
        } catch (AiException $error) {
            $this->error($error->getMessage());
            if ($error->vendorHttpStatus === null && $error->errorCode === AiException::PROVIDER_FAILED) {
                $this->line('No HTTP response. Check server DNS, HTTPS and the Gemini base URL.');
            }
            return self::FAILURE;
        }
    }
}
