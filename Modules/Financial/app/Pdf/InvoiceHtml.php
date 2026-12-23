<?php

declare(strict_types=1);

namespace Modules\Financial\Pdf;

/**
 * Pure: turns a prepared invoice document into a self-contained HTML page (letterhead, customer block,
 * lines, taxes, totals), coloured with the tenant's palette. Every value is escaped; colours and the logo
 * are validated, so nothing from the database can inject markup.
 */
final class InvoiceHtml
{
    public static function money(int $minor, string $currency): string
    {
        return $currency.' '.number_format($minor / 100, 2, '.', ' ');
    }

    public static function colour(?string $hex, string $fallback): string
    {
        return is_string($hex) && preg_match('/^#[0-9a-fA-F]{6}$/D', $hex) ? $hex : $fallback;
    }

    /** dompdf reads PNG and JPEG; anything else is left out rather than breaking the PDF. */
    public static function logo(?string $dataUri): ?string
    {
        return is_string($dataUri) && preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#D', $dataUri) ? $dataUri : null;
    }

    private static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string,mixed> $d see InvoiceDocument::build() */
    public static function render(array $d): string
    {
        $b = $d['branding'];
        $c = $d['customer'];
        $i = $d['invoice'];
        $cur = $i['currency'];
        $primary = self::colour($b['primary'] ?? null, '#b45309');
        $secondary = self::colour($b['secondary'] ?? null, '#44403c');
        $accent = self::colour($b['accent'] ?? null, '#0f766e');
        $logo = self::logo($b['logo'] ?? null);

        $rows = '';
        foreach ($d['lines'] as $l) {
            $rows .= '<tr><td>'.self::e($l['description']).'</td><td class="r">'.self::e((string) $l['quantity']).'</td><td class="r">'
                .self::e(self::money($l['unit_price_minor'], $cur)).'</td><td class="r">'.self::e(self::money($l['net_minor'], $cur)).'</td></tr>';
        }
        $totals = '<tr><td colspan="3" class="r">Subtotal</td><td class="r">'.self::e(self::money($d['subtotal_minor'], $cur)).'</td></tr>';
        foreach ($d['taxes'] as $t) {
            $totals .= '<tr><td colspan="3" class="r">'.self::e($t['name']).' ('.self::e((string) $t['rate']).'%)</td><td class="r">'.self::e(self::money($t['amount_minor'], $cur)).'</td></tr>';
        }
        $totals .= '<tr class="total"><td colspan="3" class="r">Total</td><td class="r">'.self::e(self::money($d['total_minor'], $cur)).'</td></tr>';
        if ($d['paid_minor'] > 0) {
            $totals .= '<tr><td colspan="3" class="r">Paid</td><td class="r">'.self::e(self::money($d['paid_minor'], $cur)).'</td></tr>'
                .'<tr class="total"><td colspan="3" class="r">Balance due</td><td class="r">'.self::e(self::money($d['total_minor'] - $d['paid_minor'], $cur)).'</td></tr>';
        }

        $org = '<strong>'.self::e($b['name']).'</strong>';
        foreach (['address', 'email', 'phone'] as $k) {
            if (! empty($b[$k])) {
                $org .= '<br>'.nl2br(self::e($b[$k]));
            }
        }
        if (! empty($b['tax_number'])) {
            $org .= '<br>Tax no. '.self::e($b['tax_number']);
        }

        $cust = '<strong>'.self::e($c['name']).'</strong>';
        foreach (['address', 'email', 'phone'] as $k) {
            if (! empty($c[$k])) {
                $cust .= '<br>'.nl2br(self::e($c[$k]));
            }
        }
        if (! empty($c['tax_number'])) {
            $cust .= '<br>Tax no. '.self::e($c['tax_number']);
        }

        $logoHtml = $logo ? '<img class="logo" src="'.$logo.'" alt="">' : '';
        $due = $i['due_date'] ? '<br>Due: '.self::e($i['due_date']) : '';

        return '<!doctype html><html><head><meta charset="utf-8"><title>'.self::e($i['reference']).'</title><style>'
            .'body{font-family:DejaVu Sans,Arial,sans-serif;font-size:12px;color:'.$secondary.';margin:0}'
            .'h1{color:'.$primary.';font-size:26px;margin:0}'
            .'.head{border-bottom:3px solid '.$primary.';padding-bottom:12px;margin-bottom:18px}'
            .'.logo{max-height:60px;max-width:200px}'
            .'.meta td{vertical-align:top;padding:0 18px 0 0}'
            .'table.items{width:100%;border-collapse:collapse;margin-top:18px}'
            .'.items th{background:'.$primary.';color:#fff;text-align:left;padding:6px}'
            .'.items td{border-bottom:1px solid #ddd;padding:6px}'
            .'.r{text-align:right}.total td{font-weight:bold;color:'.$accent.';border-top:2px solid '.$accent.'}'
            .'.foot{margin-top:28px;font-size:10px;color:#777}'
            .'</style></head><body>'
            .'<table class="head" width="100%"><tr><td>'.$logoHtml.'<div>'.$org.'</div></td>'
            .'<td class="r"><h1>INVOICE</h1>'.self::e($i['reference']).'<br>Date: '.self::e($i['issue_date']).$due.'</td></tr></table>'
            .'<table class="meta"><tr><td><div style="color:'.$primary.'">Bill to</div>'.$cust.'</td></tr></table>'
            .'<table class="items"><thead><tr><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Amount</th></tr></thead><tbody>'
            .$rows.$totals.'</tbody></table>'
            .'<div class="foot">Please quote '.self::e($i['reference']).' when paying.</div>'
            .'</body></html>';
    }
}
