<!doctype html>
<html lang="ru"><head><meta charset="utf-8">
<style>
@page { margin: 42pt 38pt 55pt }
body { font: 10pt/1.45 "DejaVu Sans"; color:#302823; overflow-wrap:break-word; }
h1,h2,h3,p { margin:0 0 6pt; word-wrap:break-word }
h1 { font-size:16pt }
h2 { font-size:14pt; margin-top:16pt; page-break-after:avoid }
h3 { font-size:11pt; padding:7pt; background:#f6eee7; page-break-after:avoid }
small { color:#74533b; font-size:9pt }
.line { padding-bottom:6pt; border-bottom:1pt solid #e9d4c2; margin-bottom:9pt }
.block {page-break-inside:avoid}
.answers {page-break-before:always}
</style></head>
<body>
<small>comolator</small>
<h1>{{ $header[0] }}</h1>
@foreach(array_slice($header,1) as $line)<p>{{ $line }}</p>@endforeach
<h2>Сводка</h2>
@forelse(array_slice($summary,1) as $row)
<div class="block line"><b>{{ $row[0] }} · {{ $row[1] }}</b><br>
@foreach(array_slice($row,2) as $i=>$value)
{{ $summary[0][$i+2] }} {{ $value }}{{ $loop->last ? '' : '   /   ' }}
@endforeach
</div>
@empty <p>Участников нет.</p> @endforelse
@if(count($details)>1)
<h2 class="answers">Подробные ответы</h2>
@php($lastId=null)
@foreach(array_slice($details,1) as $row)
@if($row[2]!==$lastId)
<h3>{{ $row[0] }} · {{ $row[1] }} · № {{ $row[2] }}</h3>
@php($lastId=$row[2])
@endif
<small>Вопрос № {{ $row[3] }} · Позиция {{ $row[4] }} · Балл {{ $row[7] }} · {{ $row[8] }}</small>
<p>{!! nl2br(e($row[5])) !!}</p>
<p class="line">Ответ · {!! nl2br(e($row[6] === '' ? 'Без ответа' : $row[6])) !!}</p>
@endforeach
@endif
</body></html>