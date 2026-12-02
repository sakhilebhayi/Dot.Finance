@props(['caption', 'scroll' => false, 'keep' => false, 'wide' => false])
{{-- A ruled table: a caption, <th scope>, a sticky header and, below 720px, a list of cards (every <td> carries its
     data-label). `scroll` is for tables too wide for cards (the tie-out); `keep` stops the card mode altogether; `wide` is for a table
     that is too wide for the page on a big screen but still becomes cards on a small one (a form with a row of inputs).
     A wrapper that can scroll is a named region and a tab stop, so a keyboard can reach and scroll it (WCAG 2.1.1, EA-4 A-03). --}}
<div @class(['fx-tablewrap', 'table-scroll', 'fx-tablewrap--scroll' => $scroll, 'fx-tablewrap--wide' => $wide])
     @if ($scroll || $wide) tabindex="0" role="region" aria-label="{{ $caption }}" @endif>
    <table {{ $attributes->class(['fx-table', 'fx-table--keep' => $keep || $scroll]) }}>
        <caption class="sr-only">{{ $caption }}</caption>
        {{ $slot }}
    </table>
</div>
