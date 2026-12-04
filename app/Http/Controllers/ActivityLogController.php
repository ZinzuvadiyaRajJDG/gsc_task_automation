<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

/** Step 34: searchable activity log. Administrators see everything; members only their own actions and their clients' events. */
class ActivityLogController extends Controller
{
    public const GROUPS = [
        'auth' => 'Sign-in and sign-out', 'user' => 'Users', 'client' => 'Clients', 'gsc' => 'Search Console', 'analysis' => 'Analyses',
        'opportunity' => 'Opportunities', 'gemini' => 'Gemini', 'task' => 'Tasks', 'rules' => 'SEO rules', 'settings' => 'Settings',
        'scheduler' => 'Scheduler and cron', 'report' => 'Reports',
    ];

    public function index(Request $request, ActivityLogger $sanitizer)
    {
        $user = $request->user();
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'client' => ['nullable', 'integer'], 'event' => ['nullable', 'string', 'max:60'],
            'status' => ['nullable', 'in:success,failure,info'], 'user' => ['nullable', 'integer'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
        ]);

        $q = ActivityLog::query()->with(['user:id,name', 'client:id,name']);
        if (! $user->isAdmin()) {
            $mine = Client::accessibleBy($user)->select('clients.id');
            $q->where(fn ($w) => $w->where('activity_logs.user_id', $user->id)->orWhereIn('activity_logs.client_id', $mine));
        }
        $like = fn (string $v) => '%'.addcslashes($v, '%_'.chr(92)).'%';
        $q->when($f['q'] ?? null, fn ($w, $v) => $w->where(fn ($x) => $x->where('description', 'like', $like($v))->orWhere('event', 'like', $like($v))))
            ->when($f['client'] ?? null, fn ($w, $v) => $w->where('activity_logs.client_id', $v))
            ->when($f['event'] ?? null, fn ($w, $v) => isset(self::GROUPS[$v]) ? $w->where('event', 'like', $v.'.%') : $w->where('event', $v))
            ->when($f['status'] ?? null, fn ($w, $v) => $w->where('status', $v))
            ->when($user->isAdmin() ? ($f['user'] ?? null) : null, fn ($w, $v) => $w->where('activity_logs.user_id', $v))
            ->when($f['from'] ?? null, fn ($w, $v) => $w->where('activity_logs.created_at', '>=', $v.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($w, $v) => $w->where('activity_logs.created_at', '<=', $v.' 23:59:59'));

        $rows = $q->latest('activity_logs.id')->paginate(30)->withQueryString();
        // Defence in depth: rows are sanitised on write, but anything older or hand-written is re-sanitised before display.
        $rows->getCollection()->transform(function ($r) use ($sanitizer) {
            $r->context = $r->context ? $sanitizer->sanitize($r->context) : null;

            return $r;
        });

        return view('logs.index', [
            'rows' => $rows, 'filters' => $f, 'groups' => self::GROUPS,
            'clients' => Client::accessibleBy($user)->orderBy('name')->get(['id', 'name']),
            'users' => $user->isAdmin() ? User::orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }
}
