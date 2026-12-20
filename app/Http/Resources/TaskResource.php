<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'title' => $this->title,
            'description' => $this->description,
            'type' => $this->type,
            'status' => $this->status,
            'approval_status' => $this->approval_status,
            'approval_decided_by' => $this->whenLoaded('approvalDecider', fn (): ?array => $this->approvalDecider ? ['id' => $this->approvalDecider->id, 'name' => $this->approvalDecider->name] : null),
            'approval_decided_at' => $this->approval_decided_at?->toISOString(),
            'estimated_minutes' => $this->estimated_minutes,
            'tracked_minutes' => $this->whenLoaded('timeEntries', fn (): int => (int) $this->timeEntries->sum('minutes')),
            'time_entries' => $this->whenLoaded('timeEntries', fn () => $this->timeEntries->map(fn ($entry): array => ['id' => $entry->id, 'minutes' => $entry->minutes, 'entry_date' => $entry->entry_date->toDateString(), 'started_at' => $entry->started_at?->toISOString(), 'note' => $entry->note, 'user' => ['id' => $entry->user->id, 'name' => $entry->user->name]])),
            'priority' => $this->priority,
            'start_date' => $this->start_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'is_milestone' => $this->is_milestone,
            'recurrence' => $this->recurrence,
            'recurrence_interval' => $this->recurrence_interval,
            'completed_at' => $this->completed_at?->toISOString(),
            'section_id' => $this->section_id,
            'project' => $this->whenLoaded('project', fn (): array => ['id' => $this->project->id, 'name' => $this->project->name]),
            'assignee' => $this->whenLoaded('assignee', fn (): ?array => $this->assignee ? ['id' => $this->assignee->id, 'name' => $this->assignee->name, 'avatar_url' => $this->assignee->avatar_path ? asset('storage/'.$this->assignee->avatar_path) : null] : null),
            'creator' => $this->whenLoaded('creator', fn (): ?array => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name, 'avatar_url' => $this->creator->avatar_path ? asset('storage/'.$this->creator->avatar_path) : null] : null),
            'created_at' => $this->created_at?->toISOString(),
            'tags' => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($tag): array => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color])),
            'predecessors' => TaskResource::collection($this->whenLoaded('predecessors')),
            'subtasks' => TaskResource::collection($this->whenLoaded('subtasks')),
            'custom_fields' => $this->whenLoaded('customFields', fn () => $this->customFields->map(fn ($field): array => ['id' => $field->id, 'name' => $field->name, 'type' => $field->type, 'value' => $field->pivot->value])),
            'blocked_by_dependency' => $this->whenLoaded('predecessors', fn (): bool => $this->predecessors->contains(fn ($task): bool => $task->status !== 'complete')),
            'comments' => $this->whenLoaded('comments', fn () => $this->comments->map(fn ($comment): array => ['id' => $comment->id, 'body' => $comment->body, 'content' => $comment->content, 'author' => ['id' => $comment->author->id, 'name' => $comment->author->name], 'created_at' => $comment->created_at->toISOString()])),
            'attachments_count' => $this->whenCounted('attachments'),
            'comments_count' => $this->whenCounted('comments'),
            'subtasks_count' => $this->whenCounted('subtasks'),
            'cover_url' => $this->whenLoaded('coverImage', fn (): ?string => $this->coverImage ? route('api.attachments.show', $this->coverImage) : null),
            'attachments' => $this->whenLoaded('attachments', fn () => $this->attachments->map(fn ($attachment): array => ['id' => $attachment->id, 'name' => $attachment->name, 'size' => $attachment->size, 'url' => route('api.attachments.show', $attachment)])),
            'activity' => $this->whenLoaded('activities', fn () => $this->activities->map(fn ($activity): array => ['id' => $activity->id, 'event' => $activity->event, 'actor' => $activity->actor?->name, 'created_at' => $activity->created_at->toISOString()])),
        ];
    }
}
