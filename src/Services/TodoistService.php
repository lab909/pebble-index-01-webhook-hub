<?php
declare(strict_types=1);

namespace Pebble\Services;

use Pebble\Exception\TodoistException;
use Pebble\Note\Note;
use Throwable;
use Psr\Log\LoggerInterface;

final readonly class TodoistService
{
    public function __construct(
        private TodoistClient $client,
        private string $parentProjectId,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function save(Note $note): array
    {
        $transcription = $note->transcription;
        if (trim($transcription) === '') {
            throw new TodoistException('Todoist requires a non-empty transcription.');
        }
        $projectId = $this->parentProjectId;
        $context = ['stage' => 'task creation', 'projectId' => $projectId, 'commentsCreated' => 0];
        try {
            $task = $this->client->post('/tasks', ['content' => $transcription, 'project_id' => $projectId]);
            $taskId = $this->id($task);
            $context['taskId'] = $taskId;

            if ($note->audio !== null) {
                $context['stage'] = 'audio upload';
                $attachment = $this->client->uploadAudio($note->audio->path, $projectId);
                $context['stage'] = 'audio comment creation';
                $this->comment($taskId, 'Audio recording', $attachment);
                ++$context['commentsCreated'];
            }
            $context['stage'] = 'info.txt upload';
            $attachment = $this->client->uploadInfo($note->infoText, $projectId);
            $context['stage'] = 'info.txt comment creation';
            $this->comment($taskId, 'Webhook information', $attachment);
            ++$context['commentsCreated'];
            unset($context['stage']);
            SafeLog::write($this->logger, 'debug', 'Todoist note saved.', $context);
            return $context;
        } catch (Throwable $exception) {
            SafeLog::write($this->logger, 'debug', 'Todoist note saving failed.', $context);
            // Retain IDs so a partial task can be found instead of silently discarded.
            throw new TodoistException($exception->getMessage(), $context
                + ($exception instanceof TodoistException ? array_intersect_key($exception->context, ['providerStatus' => true]) : []), $exception);
        }
    }

    private function comment(string $taskId, string $content, array $attachment): void
    {
        if (!isset($attachment['file_url']) || !is_string($attachment['file_url']) || $attachment['file_url'] === '') {
            throw new TodoistException('Todoist upload response is missing the file URL.');
        }
        $this->id($this->client->post('/comments', [
            'task_id' => $taskId, 'content' => $content, 'attachment' => $attachment,
        ]));
    }

    private function id(array $object): string
    {
        if (!isset($object['id']) || !is_string($object['id']) || $object['id'] === '') {
            throw new TodoistException('Todoist response is missing the object ID.');
        }
        return $object['id'];
    }
}
