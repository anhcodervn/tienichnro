<?php

use Illuminate\Pagination\LengthAwarePaginator;

test('tool pagination renders mobile page counts and preserves filtered navigation', function (int $page): void {
    $paginator = new LengthAwarePaginator(range(1, 20), 90, 20, $page, ['path' => '/tool']);
    $paginator->appends(['status' => 'error', 'q' => 'account']);
    $html = $paginator->onEachSide(1)->links('pages.tools.partials.table-pagination')->toHtml();
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);

    expect($html)->toContain('Trước', 'Sau', $page.' / 5')->not->toContain('pagination.previous', 'pagination.next');
    expect($xpath->query('//span[@aria-disabled="true"]')->length)->toBe(in_array($page, [1, 5], true) ? 1 : 0);
    foreach (['prev' => $page - 1, 'next' => $page + 1] as $direction => $destination) {
        $links = $xpath->query('//a[@rel="'.$direction.'"]');
        if ($destination < 1 || $destination > 5) {
            expect($links->length)->toBe(0);
        } else {
            expect($links->length)->toBe(1);
            parse_str(parse_url($links->item(0)->getAttribute('href'), PHP_URL_QUERY), $query);
            expect($query)->toBe(['status' => 'error', 'q' => 'account', 'page' => (string) $destination]);
        }
    }
})->with([1, 3, 5]);

test('tool pagination hides navigation when all results fit on one page', function (int $total): void {
    $paginator = new LengthAwarePaginator([], $total, 20);

    expect(trim($paginator->links('pages.tools.partials.table-pagination')->toHtml()))->toBe('');
})->with([0, 10]);
