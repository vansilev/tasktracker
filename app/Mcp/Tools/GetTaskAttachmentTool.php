<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\TaskApiService;
use App\Services\TaskAttachmentService;
use App\Services\TaskPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_attachment')]
#[Description('Load a task attachment so you can see screenshots. Pass public task number plus attachment id from get_task. Images are returned as image content; other files return metadata only.')]
#[IsReadOnly]
class GetTaskAttachmentTool extends Tool
{
    public function handle(
        Request $request,
        TaskApiService $api,
        TaskAttachmentService $attachments,
        TaskPresenter $presenter,
    ): ResponseFactory {
        $user = $api->actor($request->user() instanceof User ? $request->user() : null);
        $data = $request->validate([
            'number' => ['required', 'integer', 'min:1'],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        $attachment = $api->attachment($user, (int) $data['number'], (int) $data['id']);
        $meta = [
            ...$presenter->attachment($attachment),
            'task_number' => (int) $data['number'],
        ];

        if (! $attachment->isImage()) {
            return Response::structured([
                ...$meta,
                'note' => 'Not an image. Open this file in the task UI; MCP returns image bytes only.',
            ]);
        }

        return Response::make(Response::image(
            $attachments->contents($attachment, $user),
            $attachment->mime ?: 'image/png',
        ))->withStructuredContent($meta);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'number' => $schema->integer()->description('Public task number, e.g. 326.')->required(),
            'id' => $schema->integer()->description('Attachment id from get_task.attachments.')->required(),
        ];
    }
}
