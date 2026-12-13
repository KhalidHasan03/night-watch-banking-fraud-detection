@props(['title' => 'Nothing here yet', 'text' => null])
<div class="empty">
    <div class="empty-ico">◌</div>
    <strong>{{ $title }}</strong>
    @if ($text !== null)
        <span>{{ $text }}</span>
    @endif
</div>
