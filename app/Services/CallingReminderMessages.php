<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CallingReminderMessages
{
    public function draft(string $stage, string $previous): ?string
    {
        $key = config('call_idle_reminders.openai_key');
        $model = config('call_idle_reminders.openai_model');

        if (blank($key) || blank($model)) {
            return null;
        }

        $purpose = match ($stage) {
            'call_15', 'call_30', 'call_repeat' =>
                'Politely ask the employee to resume outbound calling.',
            'praise' =>
                'Praise the employee and encourage consistent follow-up.',
            default =>
                'Politely ask the employee to send demos to suitable leads.',
        };

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(5)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => $model,
                    'store' => false,
                    'max_completion_tokens' => 120,
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'Write one short, professional Hindi action sentence '
                                .'for a CRM notification. Use at most 16 words. '
                                .'The application supplies the factual first sentence. '
                                .'Omit names, greetings, times, durations, numbers, '
                                .'claims about the employee and emojis. '
                                .'Use different wording from the previous sentence. '
                                .'Return only the sentence.',
                        ],
                        [
                            'role' => 'user',
                            'content' => $purpose."\nPrevious sentence: ".$previous,
                        ],
                    ],
                ]);

            if (!$response->successful()) {
                Log::warning('Calling reminder AI request failed.', [
                    'stage' => $stage,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $content = $response->json('choices.0.message.content');

            if (!is_string($content)) {
                return null;
            }

            $line = trim(Str::squish($content), " \t\n\r\0\x0B\"'");

            if (
                $line === ''
                || mb_strlen($line) > 180
                || preg_match('/[\p{N}]|मिनट|मिनिट|घंट|सेकंड|minute|hour|second/iu', $line)
                || $this->normalize($line) === $this->normalize($previous)
            ) {
                return null;
            }

            return $line;
        } catch (ConnectionException) {
            Log::warning('Calling reminder AI connection failed.', [
                'stage' => $stage,
            ]);

            return null;
        }
    }

    public function build(
        string $stage,
        string $name,
        array $activity,
        ?string $draft,
        string $previous,
    ): array {
        $prefix = match (true) {
            $stage === 'praise' =>
                "वाह {$name}! पिछले 1 घंटे में आपके {$activity['demo_count']} डेमो CRM में दर्ज हुए हैं।",
            str_starts_with($stage, 'call_') && $activity['recorded_call_seconds'] === null =>
                "नमस्ते {$name}, आज आपकी कोई आउटगोइंग कॉल CRM में दर्ज नहीं हुई है।",
            str_starts_with($stage, 'call_') =>
                "नमस्ते {$name}, पिछले ".$this->duration($activity['recorded_call_seconds'])
                .' से आपकी कोई आउटगोइंग कॉल CRM में दर्ज नहीं हुई है।',
            default =>
                "नमस्ते {$name}, पिछले ".$this->duration($activity['demo_seconds'])
                .' से आपका कोई डेमो CRM में दर्ज नहीं हुआ है।',
        };

        $fallbacks = match (true) {
            $stage === 'praise' => [
                'बहुत बढ़िया काम, इसी तरह लीड्स का फॉलो-अप करते रहें।',
                'शानदार प्रयास, डेमो के बाद अगला फॉलो-अप भी तय करें।',
            ],
            str_starts_with($stage, 'call_') => [
                'कृपया अपनी अगली लीड को कॉल करके काम आगे बढ़ाएँ।',
                'अपनी कॉलिंग सूची खोलें और अगली लीड से संपर्क करें।',
            ],
            default => [
                'कृपया इच्छुक लीड्स को डेमो भेजें और CRM में दर्ज करें।',
                'अपनी हाल की कॉलों की समीक्षा करें और उपयुक्त लीड्स को डेमो भेजें।',
            ],
        };

        foreach (array_filter([$draft, ...$fallbacks]) as $line) {
            if ($this->normalize($line) !== $this->normalize($previous)) {
                return [$prefix.' '.$line, $line];
            }
        }

        return [$prefix, ''];
    }

    private function duration(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        if ($hours === 0) {
            return "{$minutes} मिनट";
        }

        return $remaining === 0
            ? "{$hours} घंटे"
            : "{$hours} घंटे {$remaining} मिनट";
    }

    private function normalize(string $line): string
    {
        return preg_replace('/[\p{P}\p{Z}\s]+/u', '', Str::lower($line)) ?? '';
    }
}