<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['workspace_id', 'task_id', 'author_id', 'body', 'content', 'asana_gid'])]
class Comment extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'content' => 'array',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * Ids of the people mentioned with the editor's mention picker.
     *
     * @return list<int>
     */
    public function mentionedUserIds(): array
    {
        $ids = [];
        $walk = function (array $node) use (&$walk, &$ids): void {
            if (($node['type'] ?? null) === 'mention' && is_numeric($node['attrs']['id'] ?? null)) {
                $ids[] = (int) $node['attrs']['id'];
            }

            foreach ($node['content'] ?? [] as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };

        $walk($this->content ?? []);

        return array_values(array_unique($ids));
    }
}
