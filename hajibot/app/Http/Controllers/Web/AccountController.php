<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\MediaBookmark;
use App\Models\MediaDownload;
use App\Models\Ticket;
use App\Services\TicketService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $downloads = MediaDownload::query()
            ->with('bundle')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $bookmarks = MediaBookmark::query()
            ->with('bundle')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $tickets = Ticket::query()
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return view('web.account.index', [
            'user' => $user,
            'downloads' => $downloads,
            'bookmarks' => $bookmarks,
            'tickets' => $tickets,
        ]);
    }

    public function tickets(Request $request): View
    {
        $tickets = Ticket::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('id')
            ->paginate(15);

        return view('web.account.tickets', compact('tickets'));
    }

    public function storeTicket(Request $request, TicketService $ticketService): RedirectResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:3', 'max:200'],
            'body' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $ticket = $ticketService->create($request->user(), $data['body'], 'web', $data['subject']);
        $ticketService->notifyAdminsNewTicket($ticket);

        return redirect()->route('account.tickets.show', $ticket)->with('status', 'تیکت شما ثبت شد.');
    }

    public function showTicket(Request $request, Ticket $ticket): View
    {
        abort_if($ticket->user_id !== $request->user()->id, 403);
        $ticket->load('messages.sender');

        return view('web.account.ticket-show', compact('ticket'));
    }

    public function replyTicket(Request $request, Ticket $ticket, TicketService $ticketService): RedirectResponse
    {
        abort_if($ticket->user_id !== $request->user()->id, 403);
        $data = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:2000'],
        ]);

        $ticketService->addUserReply($ticket, $request->user(), $data['body']);
        $ticketService->notifyAdminsNewTicket($ticket);

        return back()->with('status', 'پاسخ شما ثبت شد.');
    }
}
