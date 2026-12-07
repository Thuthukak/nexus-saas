<?php

use App\Platform\SupportDesk\TicketStatusFlow;
use App\Platform\SupportDesk\TicketStatusMessage;

it('allows only the intended status moves', function () {
    expect(TicketStatusFlow::allowed('new', 'in_progress'))->toBeTrue();
    expect(TicketStatusFlow::allowed('new', 'resolved'))->toBeTrue();
    expect(TicketStatusFlow::allowed('in_progress', 'pending'))->toBeTrue();
    expect(TicketStatusFlow::allowed('pending', 'in_progress'))->toBeTrue();
    expect(TicketStatusFlow::allowed('resolved', 'in_progress'))->toBeTrue();   // reopen
    expect(TicketStatusFlow::allowed('resolved', 'new'))->toBeFalse();
    expect(TicketStatusFlow::allowed('in_progress', 'new'))->toBeFalse();
    expect(TicketStatusFlow::allowed('new', 'new'))->toBeFalse();
    expect(TicketStatusFlow::allowed('bogus', 'new'))->toBeFalse();
    expect(TicketStatusFlow::next('resolved'))->toBe(['in_progress']);
});

it('builds a status email that uses labels, includes the public note and strips control characters', function () {
    $m = TicketStatusMessage::build('TKT-000042', "Cannot log in\r\nBcc: x@evil.test", 'in_progress', "We are looking into it.");
    expect($m['subject'])->toBe('[TKT-000042] In Progress: Cannot log in Bcc: x@evil.test');
    expect($m['subject'])->not->toContain("\n");
    expect($m['text'])->toContain('is now In Progress')->and($m['text'])->toContain('We are looking into it.');
    $plain = TicketStatusMessage::build('TKT-000001', 'Hi', 'resolved', null);
    expect($plain['text'])->not->toContain('Note from support');
    expect(TicketStatusMessage::build("tkt-1\n<b>", 'x', 'pending', '   ')['subject'])->toStartWith('[TKT-1B] Pending');
});
