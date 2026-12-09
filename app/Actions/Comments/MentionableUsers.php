<?php

namespace App\Actions\Comments;

use App\Enums\Side;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who may be @mentioned in a comment, and who a comment mentions.
 *
 * A mention is "@" followed by a person's full name, as the editor's mention picker inserts it (or as someone types it
 * in an emailed reply). Only people who can see the comment's side can be mentioned: on the client side, admins and
 * the project's clients; on the subcontractor side, admins and the project's subcontractors. So a client can mention
 * admins and fellow clients, a subcontractor admins and fellow subcontractors, and an admin anyone on the side they
 * post to. Mentioning someone adds them to the comment's notified people.
 */
class MentionableUsers
{
    public function __construct(private NotifiableUsers $notifiableUsers) {}

    /**
     * The active people the author may mention in a comment on the given side of the task, ordered by name. The author
     * is left out, as is anyone the author can't see by name.
     *
     * @return Collection<int, User>
     */
    public function for(Task $task, Side $side, User $author): Collection
    {
        return $this->notifiableUsers->for($task, $side)
            ->reject(fn (User $user): bool => $user->is($author))
            ->filter(fn (User $user): bool => $author->canSee($user))
            ->values();
    }

    /**
     * The people among $people whose "@Full Name" appears in the comment's plain text, matched without regard to case
     * or the spacing inside the name. Longer names are matched first, so "@Jo Smith" mentions Jo Smith and not Jo.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    public function mentionedIn(string $text, Collection $people): Collection
    {
        if (! str_contains($text, '@')) {
            return new Collection;
        }

        $mentioned = new Collection;

        foreach ($people->sortByDesc(fn (User $user): int => mb_strlen(trim($user->name))) as $person) {
            $words = preg_split('/\s+/u', trim($person->name), -1, PREG_SPLIT_NO_EMPTY);

            if ($words === false || $words === []) {
                continue;
            }

            $name = implode('\s+', array_map(fn (string $word): string => preg_quote($word, '/'), $words));
            $text = (string) preg_replace('/(?<![\p{L}\p{N}_])@'.$name.'(?![\p{L}\p{N}_])/iu', ' ', $text, -1, $count);

            if ($count > 0) {
                $mentioned->push($person);
            }
        }

        return $mentioned->sortBy('name')->values();
    }

    /**
     * The people a comment on the given side mentions, among those its author may mention.
     *
     * @return Collection<int, User>
     */
    public function in(string $text, Task $task, Side $side, User $author): Collection
    {
        return str_contains($text, '@') ? $this->mentionedIn($text, $this->for($task, $side, $author)) : new Collection;
    }
}
