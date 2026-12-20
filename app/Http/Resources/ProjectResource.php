<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status,
            'privacy' => $this->privacy,
            'team_id' => $this->team_id,
            'owner_id' => $this->owner_id,
            'is_favorite' => $this->whenHas('is_favorite', fn ($isFavorite): bool => (bool) $isFavorite),
            'members' => $this->whenLoaded('members', fn () => $this->members->map(fn ($member): array => ['id' => $member->id, 'name' => $member->name, 'email' => $member->email, 'role' => $member->pivot->role])),
            'latest_status' => $this->whenLoaded('statusUpdates', fn (): ?array => $this->statusUpdates->first() ? ['status' => $this->statusUpdates->first()->status, 'title' => $this->statusUpdates->first()->title, 'created_at' => $this->statusUpdates->first()->created_at->toISOString()] : null),
            'start_date' => $this->start_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'tasks_count' => $this->whenCounted('tasks'),
            'tasks' => TaskResource::collection($this->whenLoaded('tasks')),
            'sections' => $this->whenLoaded('sections', fn () => $this->sections->map(fn ($section): array => [
                'id' => $section->id,
                'name' => $section->name,
                'position' => $section->position,
                'completes_tasks' => $section->completes_tasks,
            ])),
            'custom_fields' => $this->whenLoaded('customFields'),
            'forms' => $this->whenLoaded('forms'),
        ];
    }
}
