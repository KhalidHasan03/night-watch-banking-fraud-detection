@props(['data' => []])

@php
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($json === false) {
        $json = '{}';
    }

    $pattern = '/("(?:\\\\.|[^"\\\\])*")(?=\\s*:)|("(?:\\\\.|[^"\\\\])*")|(-?\\d+(?:\\.\\d+)?(?:[eE][+-]?\\d+)?)|(\\btrue\\b|\\bfalse\\b)|(\\bnull\\b)/';

    preg_match_all($pattern, $json, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

    $html = '';
    $last = 0;

    foreach ($matches as $match) {
        [$token, $offset] = $match[0];

        if ($offset > $last) {
            $html .= e(substr($json, $last, $offset - $last));
        }

        if (($match[1][1] ?? -1) !== -1) {
            $class = 'tok-key';
        } elseif (($match[2][1] ?? -1) !== -1) {
            $class = 'tok-str';
        } elseif (($match[3][1] ?? -1) !== -1) {
            $class = 'tok-num';
        } elseif (($match[4][1] ?? -1) !== -1) {
            $class = 'tok-bool';
        } else {
            $class = 'tok-null';
        }

        $html .= '<span class="' . $class . '">' . e($token) . '</span>';
        $last = $offset + strlen($token);
    }

    $html .= e(substr($json, $last));
@endphp

<pre {{ $attributes->merge(['class' => 'code json-code']) }}>{!! $html !!}</pre>
