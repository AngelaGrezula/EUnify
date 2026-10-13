<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\{Notification, Event};
use App\Services\NotificationService;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(private NotificationService $notifications) {}

    public function index(Request $request)
    {
        $page = Notification::where('user_id',$request->user()->user_id)
            ->orderByDesc('created_at')->paginate(min((int)$request->input('per_page',20),50));

        return $this->ok($page->items(), [
            'current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total(),
        ]);
    }

    /** Backs the bell's unread dot. Indexed on (user_id, read_at). */
    public function unreadCount(Request $request)
    {
        return $this->ok([
            'unread' => Notification::where('user_id',$request->user()->user_id)->whereNull('read_at')->count(),
        ]);
    }

    public function markRead(Request $request, Notification $notification)
    {
        abort_unless($notification->user_id === $request->user()->user_id, 403);
        $notification->markRead();
        return $this->ok(['message'=>'Marked as read.']);
    }

    public function markAllRead(Request $request)
    {
        Notification::where('user_id',$request->user()->user_id)->whereNull('read_at')
            ->update(['read_at'=>now()]);
        return $this->ok(['message'=>'All notifications marked as read.']);
    }

    /** Organizer announcement to an event's audience. */
    public function announce(Request $request, Event $event)
    {
        $this->authorize('update', $event);
        $data = $request->validate([
            'title'   => ['required','string','max:255'],
            'message' => ['required','string','max:2000'],
        ]);
        $count = $this->notifications->notifyEventAudience($event, $data['title'], $data['message'], 'Announcement');
        return $this->ok(['recipients' => $count]);
    }
}
