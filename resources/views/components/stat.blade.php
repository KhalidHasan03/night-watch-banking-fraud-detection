@props(['label', 'value', 'hint' => null, 'tone' => 'default'])
<div class="stat tone-{{ $tone }}">
    <span class="stat-label">{{ $label }}</span>
    <span class="stat-value">{{ $value }}</span>
    @if ($hint !== null)
        <span class="stat-hint">{{ $hint }}</span>
    @endif
</div>
