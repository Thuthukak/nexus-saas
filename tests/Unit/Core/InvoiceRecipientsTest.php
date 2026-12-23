<?php

use Modules\Core\Notifications\NotifyInvoiceActivity;

it('notifies the actor and every permission holder exactly once', function () {
    expect(NotifyInvoiceActivity::recipientIds(5, [3, 5, 9, 3]))->toBe([5, 3, 9]);
});

it('works with no actor (a scheduled or system action) or no holders', function () {
    expect(NotifyInvoiceActivity::recipientIds(null, [4, 2]))->toBe([4, 2])
        ->and(NotifyInvoiceActivity::recipientIds(7, []))->toBe([7])
        ->and(NotifyInvoiceActivity::recipientIds(null, []))->toBe([]);
});
