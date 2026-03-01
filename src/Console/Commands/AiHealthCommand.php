<?php

namespace VaibhavJethva\LaravelAiHealth\Console\Commands;

use GuzzleHttp\Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiHealthCommand extends Command
{
    protected $signature = 'ai:health
        {--provider=* : One or more providers to check}
        {--stream : Also test streaming capability}
        {--json : Output results as JSON}
        {--fail-on=unhealthy : Exit with code 1 if any provider has this status (healthy, degraded, unhealthy)}';

    protected $description = 'Check AI provider configuration and availability';

    public function handle(): int
    {
        $providers = $this->providersToCheck();

        if ($providers === []) {
            $this->error('No AI providers configured. Check config/ai.php.');

            return 1;
        }

        $results = [];

        foreach ($providers as $name => $config) {
            $results[$name] = $this->checkProvider($name, $config);
        }

        if ($this->option('json')) {
            $this->outputJson($results);
        } else {
            $this->outputTable($results);
        }

        return $this->determineExitCode($results);
    }

    protected function providersToCheck(): array
    {
        $configured = config('ai.providers', []);
        $requested = (array) $this->option('provider');

        if ($requested === []) {
            return $configured;
        }

        $selected = [];

        foreach ($requested as $name) {
            if (array_key_exists($name, $configured)) {
                $selected[$name] = $configured[$name];
            } else {
                $this->warn("Provider [{$name}] is not configured in ai.providers.");
            }
        }

        return $selected;
    }

    protected function checkProvider(string $name, array $config): array
    {
        $driver = (string) ($config['driver'] ?? $name);
        $apiKey = (string) ($config['key'] ?? '');
        $isOllama = $driver === 'ollama';

        $result = [
            'name' => $name,
            'driver' => $driver,
            'status' => 'healthy',
            'config_valid' => $isOllama || $apiKey !== '',
            'api_key_present' => $apiKey !== '',
            'connectivity' => null,
            'streaming' => null,
            'latency_ms' => null,
            'error' => null,
        ];

        if (! $result['config_valid']) {
            $result['status'] = 'unhealthy';
            $result['error'] = 'API key is missing';

            return $result;
        }

        $connectivity = $this->testConnectivity($config);
        $result['connectivity'] = $connectivity['status'];
        $result['latency_ms'] = $connectivity['latency_ms'] ?? null;

        if ($connectivity['status'] !== 'healthy') {
            $result['status'] = $connectivity['status'];
            $result['error'] = $connectivity['error'] ?? 'Connectivity check failed';
        }

        if ((bool) $this->option('stream')) {
            $streaming = $this->testStreaming($config);
            $result['streaming'] = $streaming['status'];

            if ($streaming['status'] === 'unhealthy') {
                $result['status'] = $result['status'] === 'unhealthy' ? 'unhealthy' : 'degraded';
                $result['error'] = $streaming['error'] ?? 'Streaming check failed';
            }
        }

        return $result;
    }

    protected function testConnectivity(array $config): array
    {
        $driver = (string) ($config['driver'] ?? '');
        $start = microtime(true);

        try {
            $baseUrl = $this->baseUrl($driver, $config);
            $endpoint = $this->endpoint($driver, $config);
            $headers = $this->headers($driver, $config);
            $payload = $this->payload($driver, $config, false);

            $response = Http::withHeaders($headers)
                ->timeout(12)
                ->post($baseUrl.$endpoint, $payload);

            $latency = (int) ((microtime(true) - $start) * 1000);

            if ($response->successful()) {
                return ['status' => 'healthy', 'latency_ms' => $latency];
            }

            return [
                'status' => 'unhealthy',
                'latency_ms' => $latency,
                'error' => 'HTTP '.$response->status(),
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'unhealthy',
                'latency_ms' => (int) ((microtime(true) - $start) * 1000),
                'error' => $e->getMessage(),
            ];
        }
    }

    protected function testStreaming(array $config): array
    {
        $driver = (string) ($config['driver'] ?? '');

        try {
            $client = new Client([
                'base_uri' => $this->baseUrl($driver, $config),
                'headers' => $this->headers($driver, $config),
                'timeout' => 18,
            ]);

            $response = $client->post($this->endpoint($driver, $config), [
                'json' => $this->payload($driver, $config, true),
                'stream' => true,
            ]);

            $body = $response->getBody();
            $receivedChunk = false;

            while (! $body->eof()) {
                if ($body->read(1024) !== '') {
                    $receivedChunk = true;
                    break;
                }
            }

            return $receivedChunk
                ? ['status' => 'healthy']
                : ['status' => 'unhealthy', 'error' => 'No stream data received'];
        } catch (Throwable $e) {
            return ['status' => 'unhealthy', 'error' => $e->getMessage()];
        }
    }

    protected function baseUrl(string $driver, array $config): string
    {
        return match ($driver) {
            'anthropic' => 'https://api.anthropic.com/v1',
            'azure' => rtrim((string) ($config['url'] ?? ''), '/'),
            'cohere' => 'https://api.cohere.com/v2',
            'deepseek' => 'https://api.deepseek.com',
            'eleven' => 'https://api.elevenlabs.io/v1',
            'gemini' => 'https://generativelanguage.googleapis.com/v1beta/openai',
            'groq' => 'https://api.groq.com/openai/v1',
            'jina' => 'https://api.jina.ai/v1',
            'mistral' => 'https://api.mistral.ai/v1',
            'ollama' => rtrim((string) ($config['url'] ?? 'http://localhost:11434'), '/'),
            'openrouter' => 'https://openrouter.ai/api/v1',
            'voyageai' => 'https://api.voyageai.com/v1',
            'xai' => 'https://api.x.ai/v1',
            default => 'https://api.openai.com/v1',
        };
    }

    protected function endpoint(string $driver, array $config): string
    {
        return match ($driver) {
            'azure' => '/openai/deployments/'.($config['deployment'] ?? 'gpt-4o').'/chat/completions?api-version='.($config['api_version'] ?? '2024-10-21'),
            'cohere' => '/chat',
            'ollama' => '/api/chat',
            default => '/chat/completions',
        };
    }

    protected function headers(string $driver, array $config): array
    {
        $key = (string) ($config['key'] ?? '');
        $headers = ['Content-Type' => 'application/json'];

        if ($driver === 'azure') {
            $headers['api-key'] = $key;

            return $headers;
        }

        if ($driver === 'anthropic') {
            return $headers + [
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
            ];
        }

        if ($driver === 'ollama') {
            return $headers;
        }

        return $headers + ['Authorization' => 'Bearer '.$key];
    }

    protected function payload(string $driver, array $config, bool $stream): array
    {
        $model = $this->testModel($driver, $config);
        $messages = [['role' => 'user', 'content' => 'Reply with: ok']];

        if ($driver === 'cohere') {
            return [
                'model' => $model,
                'message' => 'Reply with: ok',
                'stream' => $stream,
            ];
        }

        if ($driver === 'anthropic') {
            return [
                'model' => $model,
                'messages' => [['role' => 'user', 'content' => 'Reply with: ok']],
                'max_tokens' => 8,
                'stream' => $stream,
            ];
        }

        return [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => 8,
            'stream' => $stream,
        ];
    }

    protected function testModel(string $driver, array $config): string
    {
        return match ($driver) {
            'anthropic' => 'claude-3-5-haiku-latest',
            'cohere' => 'command-r',
            'deepseek' => 'deepseek-chat',
            'gemini' => 'gemini-2.0-flash',
            'groq' => 'openai/gpt-oss-20b',
            'mistral' => 'mistral-small-latest',
            'ollama' => 'llama3.2',
            'openrouter' => 'openai/gpt-4o-mini',
            'voyageai' => 'voyage-3',
            'xai' => 'grok-2-latest',
            'azure' => (string) ($config['deployment'] ?? 'gpt-4o'),
            default => 'gpt-4o-mini',
        };
    }

    protected function outputTable(array $results): void
    {
        $rows = array_map(function (array $result) {
            return [
                $result['name'],
                $result['driver'],
                strtoupper($result['status']),
                $result['api_key_present'] ? 'yes' : 'no',
                $result['connectivity'] ?? 'n/a',
                $result['latency_ms'] !== null ? $result['latency_ms'].'ms' : 'n/a',
                $result['streaming'] ?? 'n/a',
                $result['error'] ?? '',
            ];
        }, array_values($results));

        $this->table(
            ['Provider', 'Driver', 'Status', 'Key', 'Connectivity', 'Latency', 'Streaming', 'Error'],
            $rows
        );
    }

    protected function outputJson(array $results): void
    {
        $summary = [
            'total' => count($results),
            'healthy' => count(array_filter($results, fn (array $r) => $r['status'] === 'healthy')),
            'degraded' => count(array_filter($results, fn (array $r) => $r['status'] === 'degraded')),
            'unhealthy' => count(array_filter($results, fn (array $r) => $r['status'] === 'unhealthy')),
        ];

        $this->line((string) json_encode([
            'timestamp' => now()->toIso8601String(),
            'providers' => array_values($results),
            'summary' => $summary,
        ], JSON_PRETTY_PRINT));
    }

    protected function determineExitCode(array $results): int
    {
        $failOn = (string) $this->option('fail-on');
        $failOn = in_array($failOn, ['healthy', 'degraded', 'unhealthy'], true) ? $failOn : 'unhealthy';

        foreach ($results as $result) {
            if (($result['status'] ?? null) === $failOn) {
                return 1;
            }
        }

        return 0;
    }
}
