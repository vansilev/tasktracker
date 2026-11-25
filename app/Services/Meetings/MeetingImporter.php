<?php

namespace App\Services\Meetings;

use App\Models\Meeting;
use Illuminate\Support\Carbon;

/** Copies meetings from Fireflies into the tracker; running it twice changes nothing. */
class MeetingImporter
{
    public function __construct(private FirefliesClient $fireflies) {}

    /**
     * The Fireflies meeting id from what a person pasted: a link such as
     * https://app.fireflies.ai/view/Title::01M83TN6RV… or /view/01M83TN6RV…, or the id itself.
     */
    public static function idFromLink(string $link): ?string
    {
        $link = trim($link);
        if (preg_match('~^https?://~i', $link)) {
            if (! str_ends_with(mb_strtolower((string) parse_url($link, PHP_URL_HOST)), 'fireflies.ai')) {
                return null;
            }
            $segments = explode('/', trim((string) parse_url($link, PHP_URL_PATH), '/'));
            $link = rawurldecode((string) end($segments));
        }
        if (str_contains($link, '::')) {
            $link = substr($link, strrpos($link, '::') + 2);
        }

        return preg_match('/^[A-Za-z0-9]{10,64}$/', $link) ? $link : null;
    }

    /** @return list<Meeting> */
    public function importRecent(int $limit = 10, bool $refresh = false): array
    {
        // Copies of our meetings that another Fireflies account recorded: never fetched again.
        $twins = Meeting::withTrashed()->whereNotNull('twin_fireflies_ids')->pluck('twin_fireflies_ids')->flatten()->all();

        $meetings = [];
        foreach ($this->fireflies->recent($limit) as $row) {
            $id = (string) $row['id'];
            $existing = Meeting::withTrashed()->where('fireflies_id', $id)->first();
            if ($existing?->trashed() || (! $existing && in_array($id, $twins, true))) {
                continue;
            }
            // A finished meeting does not change: fetch only what we do not have yet,
            // plus fresh meetings whose summary Fireflies had not finished when we took them.
            $meeting = $existing && ! $refresh && ! $this->stillProcessing($existing)
                ? $existing
                : $this->import($id);
            if (! $meeting->trashed()) {
                $meetings[$meeting->id] = $meeting;
            }
        }

        return array_values($meetings);
    }

    private function stillProcessing(Meeting $meeting): bool
    {
        return blank($meeting->summary) && $meeting->started_at->gt(now()->subDays(3));
    }

    /**
     * Copies one meeting. When it is new and the same meeting is already here under another
     * Fireflies id (two accounts recorded it), the meeting already here is returned and
     * remembers the other id. By hand: a deleted meeting comes back, and a deleted copy
     * does not stop the other one from being loaded.
     */
    public function import(string $firefliesId, bool $byHand = false): Meeting
    {
        $t = $this->fireflies->transcript($firefliesId);

        $sentences = [];
        foreach ($t['sentences'] ?? [] as $s) {
            $text = trim((string) ($s['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $sentences[] = [
                'start' => round((float) ($s['start_time'] ?? 0), 2),
                'end' => round((float) ($s['end_time'] ?? 0), 2),
                'speaker' => trim((string) ($s['speaker_name'] ?? '')) ?: '—',
                'text' => $text,
            ];
        }

        $attendees = [];
        foreach ($t['meeting_attendees'] ?? [] as $a) {
            $email = trim((string) ($a['email'] ?? ''));
            $name = trim((string) ($a['displayName'] ?? $a['name'] ?? ''));
            if ($email !== '' || $name !== '') {
                $attendees[] = ['email' => $email ?: null, 'name' => $name ?: null];
            }
        }

        $summary = $t['summary'] ?? [];
        $date = $t['date'] ?? null;
        $startedAt = is_numeric($date) ? Carbon::createFromTimestampMs((int) $date) : Carbon::parse((string) $date);
        // Stored in the app's time zone, like every other date column here.
        $startedAt = $startedAt->setTimezone((string) config('app.timezone'));

        $data = [
            'title' => (string) ($t['title'] ?: 'Встреча'),
            'started_at' => $startedAt,
            'duration_minutes' => (int) round((float) ($t['duration'] ?? 0)),
            'organizer_email' => $t['organizer_email'] ?? null,
            'meeting_link' => $t['meeting_link'] ?? null,
            // short_summary is plain prose; overview comes as Markdown bullets.
            'summary' => $summary['short_summary'] ?? $summary['overview'] ?? null,
            'keywords' => array_values(array_filter((array) ($summary['keywords'] ?? []))),
            'fireflies_action_items' => $summary['action_items'] ?? null,
            'attendees' => $attendees,
            'sentences' => $sentences,
        ];

        $id = (string) $t['id'];
        $meeting = Meeting::withTrashed()->where('fireflies_id', $id)->first();

        if (! $meeting && ($twin = $this->findTwin($data, withDeleted: ! $byHand))) {
            $twin->twin_fireflies_ids = array_values(array_unique([...($twin->twin_fireflies_ids ?? []), $id]));
            $twin->save();

            return $twin;
        }

        $meeting ??= new Meeting(['fireflies_id' => $id]);
        $meeting->fill($data);
        if ($byHand && $meeting->trashed()) {
            $meeting->deleted_at = null;
            $meeting->deleted_by = null;
        }
        $meeting->save();

        return $meeting;
    }

    /**
     * The same meeting under another Fireflies id: it started within 5 minutes and has
     * the same organizer, a shared attendee, or two shared speakers.
     *
     * @param  array<string, mixed>  $data
     */
    private function findTwin(array $data, bool $withDeleted): ?Meeting
    {
        $start = $data['started_at'];
        $query = $withDeleted ? Meeting::withTrashed() : Meeting::query();

        return $query
            ->whereBetween('started_at', [$start->copy()->subMinutes(5), $start->copy()->addMinutes(5)])
            ->orderBy('id')
            ->get()
            ->first(fn (Meeting $m) => $this->sameMeeting($m, $data));
    }

    /** @param array<string, mixed> $data */
    private function sameMeeting(Meeting $meeting, array $data): bool
    {
        $norm = fn (?string $email) => mb_strtolower(trim((string) $email));

        $organizer = $norm($data['organizer_email']);
        if ($organizer !== '' && $organizer === $norm($meeting->organizer_email)) {
            return true;
        }

        $emails = fn (array $attendees) => array_filter(array_map(fn ($a) => $norm($a['email'] ?? null), $attendees));
        if (array_intersect($emails($data['attendees']), $emails($meeting->attendees ?? [])) !== []) {
            return true;
        }

        $speakers = array_unique(array_column($data['sentences'], 'speaker'));
        $speakers = array_diff($speakers, ['—']);

        return count(array_intersect($speakers, $meeting->speakerNames())) >= 2;
    }
}
