<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    // ─── GET /api/notifications ───────────────────────────────────────────────
    // Mirrors: fetch_notifications.php

    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $page   = max(1, (int) $request->query('page', 1));
        $limit  = 10;
        $offset = ($page - 1) * $limit;

        $allowed = ['all', 'unread', 'read', 'pending', 'acknowledged', 'actioned', 'sent_by_system'];
        $filter  = strtolower(trim($request->query('filter', 'all')));
        if (!in_array($filter, $allowed, true)) {
            $filter = 'all';
        }

        $filterSql = match ($filter) {
            'unread'         => ' AND (nu.is_read = 0 OR nu.is_read IS NULL)',
            'read'           => ' AND nu.is_read = 1',
            'pending'        => ' AND nu.is_acknowledged = 0 AND nu.is_actioned = 0',
            'acknowledged'   => ' AND nu.is_acknowledged = 1',
            'actioned'       => ' AND nu.is_actioned = 1',
            'sent_by_system' => ' AND n.is_system_triggered = 1',
            default          => '',
        };

        $countSql = "
            SELECT COUNT(*) AS total
            FROM ehr_notification_users nu
            JOIN ehr_notifications n ON n.id = nu.notification_id
            WHERE nu.user_id = ? AND n.is_active = 1
            $filterSql
        ";
        $total       = DB::selectOne($countSql, [$userId])->total;
        $total_pages = (int) ceil($total / $limit);

        $sql = "
            SELECT
                nu.id AS notification_user_id,
                n.id  AS notification_id,
                n.title, n.message, n.priority, n.pid,
                n.link, n.link_tab_name, n.created_at,
                n.created_by, n.is_system_triggered,
                nu.reply_to_notification_user_id,
                CASE
                    WHEN nu.reply_to_notification_user_id IS NOT NULL AND nu.reply_to_notification_user_id > 0 THEN 1
                    WHEN child.parent_notification_user_id IS NOT NULL THEN 1
                    ELSE 0
                END AS has_thread,
                rn.title    AS replied_title,
                rn.message  AS replied_message,
                rn.is_system_triggered AS replied_is_system_triggered,
                ru.fname    AS replied_sender_fname,
                ru.lname    AS replied_sender_lname,
                ru.username AS replied_sender_username,
                u.fname     AS sender_fname,
                u.lname     AS sender_lname,
                u.username  AS sender_username,
                nu.is_acknowledged,
                nu.is_actioned
            FROM ehr_notification_users nu
            JOIN ehr_notifications n ON n.id = nu.notification_id
            LEFT JOIN users u ON u.id = n.created_by
            LEFT JOIN ehr_notification_users rnu ON rnu.id = nu.reply_to_notification_user_id
            LEFT JOIN ehr_notifications rn ON rn.id = rnu.notification_id
            LEFT JOIN users ru ON ru.id = rn.created_by
            LEFT JOIN (
                SELECT DISTINCT reply_to_notification_user_id AS parent_notification_user_id
                FROM ehr_notification_users
                WHERE reply_to_notification_user_id IS NOT NULL AND reply_to_notification_user_id > 0
            ) child ON child.parent_notification_user_id = nu.id
            WHERE nu.user_id = ? AND n.is_active = 1
            $filterSql
            ORDER BY n.id DESC
            LIMIT ? OFFSET ?
        ";

        $rows = DB::select($sql, [$userId, $limit, $offset]);

        $data = array_map(function ($row) {
            $row = (array) $row;
            $row['duration']           = $this->timeAgo($row['created_at']);
            $row['created_at_formatted'] = $this->formatDate($row['created_at']);

            $isSystem         = (int) ($row['is_system_triggered'] ?? 0) === 1;
            $senderFull       = trim(($row['sender_fname'] ?? '') . ' ' . ($row['sender_lname'] ?? ''));
            $row['is_system'] = $isSystem ? 1 : 0;
            $row['sent_by']   = $isSystem ? 'System' : ($senderFull !== '' ? $senderFull : ($row['sender_username'] ?? 'Unknown'));

            $isReplySystem         = (int) ($row['replied_is_system_triggered'] ?? 0) === 1;
            $replySenderFull       = trim(($row['replied_sender_fname'] ?? '') . ' ' . ($row['replied_sender_lname'] ?? ''));
            $row['replied_sent_by'] = $isReplySystem ? 'System' : ($replySenderFull !== '' ? $replySenderFull : ($row['replied_sender_username'] ?? 'Unknown'));

            return $row;
        }, $rows);

        return response()->json(['data' => $data, 'total_pages' => $total_pages]);
    }

    // ─── GET /api/notifications/count ────────────────────────────────────────
    // Mirrors: fetch_notification_count.php

    public function count(Request $request)
    {
        $userId = $request->user()->id;

        $row = DB::selectOne("
            SELECT COUNT(*) AS total
            FROM ehr_notification_users nu
            JOIN ehr_notifications n ON n.id = nu.notification_id
            WHERE nu.user_id = ?
              AND n.is_active = 1
              AND nu.is_acknowledged = 0
              AND nu.is_actioned = 0
        ", [$userId]);

        return response()->json((int) ($row->total ?? 0));
    }

    // ─── POST /api/notifications ──────────────────────────────────────────────
    // Mirrors: send_notification.php

    public function store(Request $request)
    {
        $request->validate([
            'title'       => 'required|string',
            'message'     => 'required|string',
            'priority'    => 'required|in:low,medium,high,critical',
            'target_user' => 'required|array|min:1',
            'target_user.*' => 'integer|min:1',
        ]);

        $createdBy   = $request->user()->id;
        $pid         = (int) ($request->input('pid', 0));
        $replyToId   = (int) ($request->input('reply_to_notification_user_id', 0));
        $targetUsers = array_values(array_unique($request->input('target_user')));

        if ($replyToId > 0) {
            $valid = DB::selectOne(
                "SELECT id FROM ehr_notification_users WHERE id = ? AND user_id = ? LIMIT 1",
                [$replyToId, $createdBy]
            );
            if (!$valid) {
                return response()->json(['status' => 'error', 'message' => 'Invalid reply context'], 422);
            }
        }

        $notificationId = DB::table('ehr_notifications')->insertGetId([
            'title'              => $request->title,
            'message'            => $request->message,
            'priority'           => $request->priority,
            'created_by'         => $createdBy,
            'source_module'      => 'USER',
            'pid'                => $pid,
            'is_system_triggered'=> 0,
        ]);

        foreach ($targetUsers as $userId) {
            DB::table('ehr_notification_users')->insert([
                'notification_id'                => $notificationId,
                'user_id'                        => $userId,
                'reply_to_notification_user_id'  => $replyToId > 0 ? $replyToId : null,
            ]);
        }

        return response()->json(['status' => 'success']);
    }

    // ─── PUT /api/notifications/{id}/acknowledge ──────────────────────────────
    // Mirrors: acknowledge_notification.php

    public function acknowledge(int $id)
    {
        DB::statement("
            UPDATE ehr_notification_users
            SET is_acknowledged = 1, acknowledged_at = NOW()
            WHERE id = ?
            LIMIT 1
        ", [$id]);

        return response()->json(['status' => 'success', 'message' => 'Notification acknowledged']);
    }

    // ─── PUT /api/notifications/{id}/action ───────────────────────────────────
    // Mirrors: action_notification.php

    public function action(Request $request, int $id)
    {
        $userId = $request->user()->id;

        DB::statement("
            UPDATE ehr_notification_users
            SET is_actioned = 1, actioned_at = NOW(),
                is_acknowledged = 1,
                acknowledged_at = IFNULL(acknowledged_at, NOW())
            WHERE id = ? AND user_id = ?
            LIMIT 1
        ", [$id, $userId]);

        return response()->json(['status' => 'success', 'message' => 'Notification marked as actioned']);
    }

    // ─── POST /api/notifications/mark-read ────────────────────────────────────
    // Mirrors: mark_notifications_read.php

    public function markRead(Request $request)
    {
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer']);

        $userId = $request->user()->id;
        $ids    = array_map('intval', $request->input('ids'));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $params   = $ids;
        $params[] = $userId;

        DB::statement("
            UPDATE ehr_notification_users
            SET is_read = 1, read_at = NOW()
            WHERE is_read = 0
              AND id IN ($placeholders)
              AND user_id = ?
        ", $params);

        return response()->json(['status' => 'success', 'message' => 'Notifications marked as read']);
    }

    // ─── GET /api/notifications/thread ───────────────────────────────────────
    // Mirrors: fetch_notification_thread.php

    public function thread(Request $request)
    {
        $request->validate(['notification_user_id' => 'required|integer|min:1']);

        $currentUserId         = $request->user()->id;
        $seedNotificationUserId = (int) $request->query('notification_user_id');
        $page  = max(1, (int) $request->query('page', 1));
        $limit = min(max((int) $request->query('limit', 100), 1), 500);

        // Verify access
        $seedRow = DB::selectOne("
            SELECT nu.id
            FROM ehr_notification_users nu
            JOIN ehr_notifications n ON n.id = nu.notification_id
            WHERE nu.id = ? AND n.is_active = 1
              AND (nu.user_id = ? OR n.created_by = ?)
            LIMIT 1
        ", [$seedNotificationUserId, $currentUserId, $currentUserId]);

        if (!$seedRow) {
            return response()->json(['status' => 'error', 'message' => 'Thread not found or access denied'], 404);
        }

        // Walk up to root
        $rootId  = $seedNotificationUserId;
        $seenUp  = [];
        $walker  = $seedNotificationUserId;
        while ($walker > 0 && !isset($seenUp[$walker])) {
            $seenUp[$walker] = true;
            $rootId = $walker;
            $parent = DB::selectOne(
                "SELECT reply_to_notification_user_id FROM ehr_notification_users WHERE id = ? LIMIT 1",
                [$walker]
            );
            $parentId = (int) ($parent->reply_to_notification_user_id ?? 0);
            if ($parentId <= 0) break;
            $walker = $parentId;
        }

        // BFS to collect thread
        $threadRows = [];
        $visited    = [];
        $queue      = [$rootId];

        while (!empty($queue)) {
            $currentId = (int) array_shift($queue);
            if ($currentId <= 0 || isset($visited[$currentId])) continue;

            $visited[$currentId] = true;
            $node = DB::selectOne("
                SELECT
                    nu.id AS notification_user_id,
                    nu.user_id AS recipient_user_id,
                    nu.reply_to_notification_user_id,
                    n.id AS notification_id,
                    n.title, n.message, n.priority, n.pid,
                    n.created_at, n.created_by, n.is_system_triggered,
                    u.fname AS sender_fname,
                    u.lname AS sender_lname,
                    u.username AS sender_username
                FROM ehr_notification_users nu
                JOIN ehr_notifications n ON n.id = nu.notification_id
                LEFT JOIN users u ON u.id = n.created_by
                WHERE nu.id = ? AND n.is_active = 1
                LIMIT 1
            ", [$currentId]);

            if (!$node) continue;
            $threadRows[] = (array) $node;

            $children = DB::select(
                "SELECT id FROM ehr_notification_users WHERE reply_to_notification_user_id = ? ORDER BY id ASC",
                [$currentId]
            );
            foreach ($children as $child) {
                $queue[] = (int) $child->id;
            }
        }

        // Sort by created_at asc
        usort($threadRows, function ($a, $b) {
            $at = strtotime($a['created_at'] ?? '');
            $bt = strtotime($b['created_at'] ?? '');
            return $at === $bt
                ? (int) $a['notification_user_id'] <=> (int) $b['notification_user_id']
                : $at <=> $bt;
        });

        $thread = array_map(function ($row) use ($currentUserId) {
            $isSystem   = (int) ($row['is_system_triggered'] ?? 0) === 1;
            $senderFull = trim(($row['sender_fname'] ?? '') . ' ' . ($row['sender_lname'] ?? ''));
            $sentBy     = $isSystem ? 'System' : ($senderFull !== '' ? $senderFull : ($row['sender_username'] ?? 'Unknown'));

            return [
                'notification_user_id'    => (int) $row['notification_user_id'],
                'notification_id'         => (int) $row['notification_id'],
                'title'                   => (string) $row['title'],
                'message'                 => (string) $row['message'],
                'priority'                => (string) $row['priority'],
                'pid'                     => (int) $row['pid'],
                'created_at'              => $row['created_at'],
                'created_at_formatted'    => $this->formatDate($row['created_at']),
                'created_by'              => (int) $row['created_by'],
                'is_mine'                 => (int) $row['created_by'] === $currentUserId ? 1 : 0,
                'sent_by'                 => $sentBy,
            ];
        }, $threadRows);

        $totalMessages = count($thread);
        $totalPages    = max(1, (int) ceil($totalMessages / $limit));
        $page          = min($page, $totalPages);

        // Page 1 = latest messages (reverse pagination like a chat)
        $pageFromStart = $totalPages - $page + 1;
        $offset        = ($pageFromStart - 1) * $limit;
        $pagedThread   = array_slice($thread, $offset, $limit);

        return response()->json([
            'status'                          => 'success',
            'thread_root_notification_user_id'=> $rootId,
            'thread'                          => $pagedThread,
            'current_page'                    => $page,
            'page_size'                       => $limit,
            'total_messages'                  => $totalMessages,
            'total_pages'                     => $totalPages,
        ]);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function timeAgo(string $datetime): string
    {
        $now  = new \DateTime();
        $past = new \DateTime($datetime);
        $diff = $now->diff($past);

        if ($diff->y > 0) return $diff->y . ' year'   . ($diff->y > 1 ? 's' : '') . ' ago';
        if ($diff->m > 0) return $diff->m . ' month'  . ($diff->m > 1 ? 's' : '') . ' ago';
        if ($diff->d > 0) return $diff->d . ' day'    . ($diff->d > 1 ? 's' : '') . ' ago';
        if ($diff->h > 0) return $diff->h . ' hour'   . ($diff->h > 1 ? 's' : '') . ' ago';
        if ($diff->i > 0) return $diff->i . ' minute' . ($diff->i > 1 ? 's' : '') . ' ago';
        return 'Just now';
    }

    private function formatDate(?string $datetime): string
    {
        if (!$datetime) return '';
        [$date, $time] = array_pad(explode(' ', $datetime, 2), 2, '');
        $parts = explode('-', $date);
        if (count($parts) === 3) {
            return $parts[2] . '/' . $parts[1] . '/' . $parts[0] . ' ' . $time;
        }
        return $datetime;
    }
}
