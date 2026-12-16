<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\ClassroomGroup;
use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class RoomReport
{
    private static function header(Classroom $room, string $title, string $status): array
    {
        $groups = ClassroomGroup::where('classroom_id', $room->id)->pluck('group_name_snapshot')->implode(', ');

        return [$title, $room->title.' · '.$room->created_at->timezone('Europe/Moscow')->format('d.m.Y H:i'), 'Группы · '.($groups ?: '—'), $status];
    }

    public static function attendance(Classroom $room, array $rows): array
    {
        $header = self::header($room, 'Посещаемость', $room->status === 'active' ? 'Предварительный отчёт' : 'Занятие завершено');
        $header[] = 'Отметились · '.collect($rows)->where('present', true)->count().' из '.count($rows);
        $summary = [['ФИО', 'Группа', 'Источник', 'Участник', 'Отметка', 'Время, МСК']];
        foreach ($rows as $s) {
            $summary[] = [$s['name'], $s['group'], $s['target'] === 'seat' ? 'Список группы' : 'Вход по имени', $s['participant'] ? '№ '.$s['participant'] : 'Не вошёл', $s['present'] ? 'На паре' : 'Нет отметки', $s['time'] ?? '—'];
        }

        return compact('header', 'summary') + ['details' => []];
    }

    public static function results(Classroom $room, array $report): array
    {
        $phase = ['missed' => 'Не начат', 'running' => 'Проходит', 'timeout' => 'Время истекло', 'submitted' => 'Отправлен', 'closed' => 'Завершён'];
        $status = match ($report['state']) {
            'open' => 'Предварительный отчёт · приём открыт',
            'closed' => 'Предварительный отчёт · приём завершён',
            'published' => 'Результаты опубликованы',default => throw new \LogicException('Unknown run state'),
        };
        $title = ($report['mode'] === 'quick' ? 'Быстрый вопрос' : 'Тест').' № '.$report['id'].' · '.$report['title'];
        $header = self::header($room, $title, $status);
        $started = collect($report['students'])->where('phase', '!=', 'missed')->count();
        $header[] = 'Участников · '.count($report['students']).'    Начали · '.$started.'    Завершили · '.$report['finished'];
        $header[] = 'Ожидают проверки · '.$report['pending'].'    Среднее · '.($report['average'] === null ? '—' : $report['average'].'%');
        $summary = [['ФИО', 'Группа', '№', 'Попытка', 'Выполнено, %', 'Баллы из '.$report['total'], 'Итог, %', 'Проверка']];
        $details = [['ФИО', 'Группа', '№', 'Код вопроса', 'Позиция', 'Вопрос', 'Ответ', 'Балл', 'Состояние']];
        foreach ($report['students'] as $s) {
            $identity = [$s['name'], $s['group'], $s['id']];
            $answers = collect($s['answers'])->keyBy('key');
            $pending = $answers->contains(fn ($a) => $a['score'] === null);
            $summary[] = array_merge($identity, [$phase[$s['phase']], $s['progress'] ?? '—', $s['points'] ?? '—', $s['percent'] ?? '—', $pending ? 'Ожидает проверки' : match ($s['phase']) {
                'missed' => '—','running' => 'Черновик',default => 'Проверено'
            }]);
            foreach ($report['columns'] as $q) {
                $a = $answers->get($q['key']);
                $details[] = array_merge($identity, [$q['key'], $a['position'] ?? '—', $q['text'], $a['value'] ?? '—', $a['score'] ?? '—', $a['status'] ?? 'Не назначен']);
            }
        }

        return compact('header', 'summary', 'details') + ['total' => $report['total']];
    }

    public static function download(array $data, string $format, string $name)
    {
        if ($format === 'pdf') {
            $pdf = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
            $pdf->loadHtml(view('report', $data)->render(), 'UTF-8');
            $pdf->setPaper('A4');
            $pdf->render();
            $pdf->getCanvas()->page_text(485, 805, '{PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 9);

            return response($pdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"', 'Cache-Control' => 'private, no-store']);
        }
        $book = new Spreadsheet;
        foreach (['Сводка' => $data['summary'], 'Ответы' => $data['details']] as $title => $rows) {
            if (! $rows) {
                continue;
            }
            $sheet = $title === 'Сводка' ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($title);
            $end = Coordinate::stringFromColumnIndex(count($rows[0]));
            $i = 1;
            foreach ($data['header'] as $line) {
                $sheet->mergeCells("A$i:$end$i");
                $sheet->setCellValueExplicit('A'.$i, $line, DataType::TYPE_STRING);
                $sheet->getRowDimension($i)->setRowHeight(min(400, 24 + 16 * intdiv(mb_strlen($line), 95)));
                $i++;
            }
            $first = $i;
            foreach ($rows[0] as $n => $label) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($n + 1))->setWidth(match ($label) {
                    'ФИО' => 32,'Вопрос','Ответ' => 50,'Состояние','Проверка' => 28,'№' => 9,default => 20
                });
            }
            foreach ($rows as $row) {
                foreach ($row as $n => $value) {
                    // User content is always literal, even if it starts with a formula prefix.
                    $numeric = $i > $first && in_array($rows[0][$n], ['Балл', 'Выполнено, %', 'Итог, %', 'Баллы из '.($data['total'] ?? '')], true) && is_numeric($value);
                    $sheet->setCellValueExplicit([$n + 1, $i], $numeric ? (float) $value : $value, $numeric ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
                $i++;
            }
            $sheet->getStyle('A1:'.$end.($i - 1))->getAlignment()->setWrapText(true)->setVertical('center');
            $sheet->getStyle("A$first:$end$first")->getFont()->setBold(true);
            $sheet->getStyle("A$first:$end$first")->getFill()->setFillType('solid')->getStartColor()->setRGB('E9D4C2');
            $sheet->freezePane('C'.($first + 1));
            $sheet->setAutoFilter("A$first:$end".($i - 1));
        }

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }
}
