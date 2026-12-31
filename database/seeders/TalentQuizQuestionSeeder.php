<?php

namespace Database\Seeders;

use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\TalentApplications\Domain\Models\TalentQuizQuestion;
use Illuminate\Database\Seeder;

class TalentQuizQuestionSeeder extends Seeder
{
    public function run(): void
    {
        $bank = [
            'Backend Developer' => [
                $this->choice('Which HTTP response code indicates that a resource was created?', ['200', '201', '204', '404'], 1),
                $this->choice('Why wrap related writes in a database transaction?', ['To cache query results', 'To rename columns', 'To commit or roll back the writes together', 'To skip validation'], 2),
                $this->text('An API request creates an order, but the client retries after a timeout. How would you prevent duplicate orders?'),
            ],
            'Frontend Developer' => [
                $this->choice('Which HTML element represents an action such as opening a dialog?', ['<article>', '<span>', '<label>', '<button>'], 3),
                $this->choice('Which browser API can cancel a pending fetch request?', ['AbortController', 'IntersectionObserver', 'MutationObserver', 'URLSearchParams'], 0),
                $this->text('A user types several search queries quickly. How would you keep an older response from replacing the results of the latest query?'),
            ],
            'Mobile App Developer' => [
                $this->choice('Which UI behavior is best when a network request fails and can be retried?', ['Clear all user input', 'Keep the input and offer Retry', 'Close the app', 'Show a spinner indefinitely'], 1),
                $this->choice('Where should a mobile app keep an access token between sessions?', ['Application logs', 'A public downloads folder', 'The platform secure credential store', 'An analytics event'], 2),
                $this->text('Explain how you would restore a partially completed form when the user returns to the app after it was closed.'),
            ],
            'QA Engineer' => [
                $this->choice('A field accepts values from 1 to 20 inclusive. Which set best tests both boundaries?', ['1, 10, 20', '2, 3, 4', '5, 10, 15', '0, 1, 20, 21'], 3),
                $this->choice('Which detail best helps someone reproduce an intermittent defect?', ['The steps, environment, and observed result', 'The reporter’s name only', 'The release date only', 'A priority label only'], 0),
                $this->text('List the cases you would test for a timed quiz that automatically submits the last saved answers.'),
            ],
            'Data Analyst' => [
                $this->choice('Which measure is generally least affected by one unusually large value?', ['Mean', 'Sum', 'Median', 'Maximum'], 2),
                $this->choice('Which SQL clause filters groups after aggregation?', ['WHERE', 'HAVING', 'ORDER BY', 'LIMIT'], 1),
                $this->text('Revenue dropped compared with last month. What checks would you run before presenting an explanation?'),
            ],
            'UI/UX Designer' => [
                $this->choice('Which design supports people who cannot distinguish a red error border?', ['Add a clear error message beside the field', 'Use a darker shade of red only', 'Remove the label', 'Move the field lower on the page'], 0),
                $this->choice('What is the main goal of a usability test?', ['Choose the final font', 'Count rendered screens', 'Measure database latency', 'Observe whether users can complete tasks'], 3),
                $this->text('Describe how you would design and test the screen that explains why an application step is locked.'),
            ],
        ];

        $titles = JobTitle::query()
            ->whereIn('name', array_keys($bank))
            ->where('is_active', true)
            ->get(['id', 'name']);

        foreach ($titles as $title) {
            foreach ($bank[$title->name] as $question) {
                TalentQuizQuestion::query()->firstOrCreate(
                    ['job_title_id' => $title->id, 'prompt' => $question['prompt']],
                    $question,
                );
            }
        }
    }

    private function choice(string $prompt, array $options, int $correctOptionIndex): array
    {
        return [
            'type' => 'multiple_choice',
            'prompt' => $prompt,
            'options' => $options,
            'correct_option_index' => $correctOptionIndex,
            'is_active' => true,
        ];
    }

    private function text(string $prompt): array
    {
        return ['type' => 'text', 'prompt' => $prompt, 'is_active' => true];
    }
}
