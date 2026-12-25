<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Services\TicketService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TicketAdminController extends Controller
{
    public function index(Request $request): View
    {
        $status = (string) $request->query('status', 'open');
        $query = Ticket::query()->with(['user', 'messages']);
        if (in_array($status, ['open', 'answered', 'closed'], true)) {
            $query->where('status', $status);
        }
        $tickets = $query->orderByDesc('id')->paginate(15)->withQueryString();

        return view('admin.tickets.index', compact('tickets', 'status'));
    }

    public function show(Ticket $ticket): View
    {
        $ticket->load(['user', 'messages.sender']);

        return view('admin.tickets.show', compact('ticket'));
    }

    public function reply(Request $request, Ticket $ticket, TicketService $ticketService): RedirectResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2000'],
        ]);

        $delivered = $ticketService->replyAsAdmin($ticket, $request->user(), $data['body']);
        $savedInSite = $delivered || $ticket->channel === 'web';

        return back()->with(
            $savedInSite ? 'status' : 'error',
            $delivered
                ? 'پاسخ ثبت و به کاربر ارسال شد.'
                : ($savedInSite
                    ? 'پاسخ در سایت ثبت شد (اما ارسال اعلان به تلگرام کاربر ناموفق بود).'
                    : 'پاسخ ثبت نشد چون ارسال تلگرامی ناموفق بود (کاربر ربات را بلاک کرده است).')
        );
    }

    public function close(Ticket $ticket, TicketService $ticketService): RedirectResponse
    {
        $ticketService->close($ticket);

        return back()->with('status', 'تیکت بسته شد.');
    }

    public function reopen(Ticket $ticket): RedirectResponse
    {
        $ticket->status = 'open';
        $ticket->save();

        return back()->with('status', 'تیکت مجددا باز شد.');
    }
}
