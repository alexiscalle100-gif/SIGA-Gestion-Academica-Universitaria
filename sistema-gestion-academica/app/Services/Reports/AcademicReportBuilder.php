<?php

namespace App\Services\Reports;

use App\Models\ActivityLog;
use App\Models\Career;
use App\Models\CurriculumItem;
use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\Tuition;
use App\Models\User;
use Illuminate\Support\Carbon;

class AcademicReportBuilder
{
    public function offeringsByDate(
        ?int $facultyId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $status = null
    ): array {
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        $offerings = Offering::query()
            ->with(['subject.faculty', 'teacher', 'semester'])
            ->withCount('activeEnrollments')
            ->when($facultyId, fn ($q) => $q->whereHas('subject', fn ($sq) => $sq->where('faculty_id', $facultyId)))
            ->when($from, fn ($q) => $q->whereDate('start_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('start_date', '<=', $to))
            ->orderByDesc('start_date')
            ->orderBy('shift')
            ->get()
            ->when($status, fn ($col) => $col->filter(fn (Offering $o) => $o->computedStatus() === $status))
            ->values();

        $rows = $offerings->map(fn (Offering $o) => [
            $o->semester->code,
            $o->monthLabel(),
            $o->subject->code,
            $o->subject->name,
            $o->subject->faculty->code ?? '—',
            $o->scheduleText(),
            $o->teacherLabel(),
            $o->classroomLabel(),
            $o->start_date->format('d/m/Y'),
            $o->end_date->format('d/m/Y'),
            "{$o->active_enrollments_count} / {$o->max_capacity}",
            $o->statusLabel(),
        ])->all();

        $totalEnrolled = $offerings->sum('active_enrollments_count');

        return [
            'title' => 'Reporte de Ofertas Académicas por Fecha',
            'subtitle' => $this->rangeLabel($dateFrom, $dateTo),
            'filename' => 'ofertas_academicas_'.now()->format('Ymd'),
            'meta' => [
                'Rango de fechas' => $this->rangeLabel($dateFrom, $dateTo),
                'Estado filtrado' => $status ? ucfirst(str_replace('_', ' ', $status)) : 'Todos',
                'Total ofertas' => (string) $offerings->count(),
            ],
            'columns' => ['Semestre', 'Mes', 'Código', 'Materia', 'Fac.', 'Horario', 'Docente', 'Aula', 'Inicio', 'Fin', 'Inscritos', 'Estado'],
            'rows' => $rows,
            'summary' => [
                'Total ofertas mostradas' => (string) $offerings->count(),
                'Total estudiantes inscritos' => (string) $totalEnrolled,
                'Ofertas activas / en curso' => (string) $offerings->filter(fn (Offering $o) => in_array($o->computedStatus(), [Offering::STATUS_ENABLED, Offering::STATUS_IN_PROGRESS], true))->count(),
            ],
        ];
    }

    public function enrollmentsByDate(
        ?int $facultyId = null,
        ?int $careerId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $status = null
    ): array {
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        $enrollments = Enrollment::query()
            ->with(['student.career', 'career.faculty', 'subject.faculty', 'offering', 'semester'])
            ->when($facultyId, fn ($q) => $q->whereHas('career', fn ($cq) => $cq->where('faculty_id', $facultyId)))
            ->when($careerId, fn ($q) => $q->where('career_id', $careerId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($from, fn ($q) => $q->whereDate('enrolled_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('enrolled_at', '<=', $to))
            ->orderByDesc('enrolled_at')
            ->get();

        $rows = $enrollments->map(fn (Enrollment $e) => [
            $e->enrolled_at?->format('d/m/Y H:i') ?? '—',
            $e->student->code ?? ('EST-'.$e->student->id),
            $e->student->name,
            $e->career?->code ?? ($e->student->career?->code ?? '—'),
            $e->career?->faculty?->code ?? ($e->subject->faculty?->code ?? '—'),
            $e->subject->code.' - '.$e->subject->name,
            $e->offering?->shiftLabel() ?? '—',
            '#'.$e->attempt_number,
            $e->final_score !== null ? (string) $e->final_score : '—',
            $e->statusLabel(),
        ])->all();

        return [
            'title' => 'Reporte de Inscripciones por Fecha',
            'subtitle' => $this->rangeLabel($dateFrom, $dateTo),
            'filename' => 'inscripciones_'.now()->format('Ymd'),
            'meta' => [
                'Rango de fechas' => $this->rangeLabel($dateFrom, $dateTo),
                'Carrera' => $careerId ? (Career::find($careerId)?->name ?? 'Seleccionada') : 'Todas',
                'Total inscripciones' => (string) $enrollments->count(),
            ],
            'columns' => ['Fecha Inscripción', 'Código', 'Estudiante', 'Carrera', 'Fac.', 'Materia', 'Turno', 'Intento', 'Nota Final', 'Estado'],
            'rows' => $rows,
            'summary' => [
                'Total inscripciones' => (string) $enrollments->count(),
                'En curso' => (string) $enrollments->where('status', Enrollment::STATUS_IN_PROGRESS)->count(),
                'Aprobadas' => (string) $enrollments->where('status', Enrollment::STATUS_PASSED)->count(),
                'Reprobadas / Anuladas' => (string) ($enrollments->where('status', Enrollment::STATUS_FAILED)->count() + $enrollments->where('status', Enrollment::STATUS_ANNULLED)->count()),
            ],
        ];
    }

    public function tuitionsByDate(
        ?int $careerId = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?string $status = null
    ): array {
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        $tuitions = Tuition::query()
            ->with(['student', 'career.faculty', 'semester', 'activator'])
            ->when($careerId, fn ($q) => $q->where('career_id', $careerId))
            ->when($status === 'activa', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactiva', fn ($q) => $q->where('is_active', false))
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->get();

        $rows = $tuitions->map(fn (Tuition $t) => [
            $t->semester->code,
            ($t->activated_at ?? $t->created_at)?->format('d/m/Y H:i') ?? '—',
            $t->student->code ?? ('EST-'.$t->student->id),
            $t->student->name,
            $t->career->name,
            $t->career->faculty->code ?? '—',
            (string) $t->max_subjects.' mat.',
            $t->is_active ? 'Activa' : 'Inactiva',
        ])->all();

        return [
            'title' => 'Reporte de Matrículas Semestrales por Fecha',
            'subtitle' => $this->rangeLabel($dateFrom, $dateTo),
            'filename' => 'matriculas_'.now()->format('Ymd'),
            'meta' => [
                'Rango de fechas' => $this->rangeLabel($dateFrom, $dateTo),
                'Total matrículas' => (string) $tuitions->count(),
            ],
            'columns' => ['Semestre', 'Fecha Registro/Act.', 'Código', 'Estudiante', 'Carrera', 'Fac.', 'Cupo', 'Estado'],
            'rows' => $rows,
            'summary' => [
                'Total matrículas' => (string) $tuitions->count(),
                'Matrículas activas' => (string) $tuitions->where('is_active', true)->count(),
                'Matrículas inactivas' => (string) $tuitions->where('is_active', false)->count(),
            ],
        ];
    }

    public function activityLogsByDate(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        $logs = ActivityLog::query()
            ->with('user')
            ->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to))
            ->latest()
            ->limit(150)
            ->get();

        $rows = $logs->map(fn (ActivityLog $l) => [
            $l->created_at?->format('d/m/Y H:i') ?? '—',
            $l->user?->name ?? 'Sistema',
            $l->user?->roleLabel() ?? 'Sistema',
            $l->action,
            $l->description,
        ])->all();

        return [
            'title' => 'Bitácora de Movimientos del Sistema por Fecha',
            'subtitle' => $this->rangeLabel($dateFrom, $dateTo),
            'filename' => 'bitacora_siga_'.now()->format('Ymd'),
            'meta' => [
                'Rango de fechas' => $this->rangeLabel($dateFrom, $dateTo),
                'Eventos listados' => (string) $logs->count(),
            ],
            'columns' => ['Fecha y Hora', 'Usuario', 'Rol', 'Acción', 'Descripción'],
            'rows' => $rows,
            'summary' => [
                'Total eventos mostrados' => (string) $logs->count(),
            ],
        ];
    }

    public function subjectsByCareer(?Career $career = null): array
    {
        $items = CurriculumItem::query()
            ->with(['career.faculty', 'subject', 'prerequisites'])
            ->when($career, fn ($q) => $q->where('career_id', $career->id))
            ->orderBy('career_id')
            ->orderBy('level')
            ->orderBy('month_in_level')
            ->get();

        $rows = $items->map(function (CurriculumItem $item) {
            $prereqs = $item->prerequisites->pluck('code')->all();
            if ($item->requires_full_level) {
                $prereqs[] = "Nivel {$item->requires_full_level} completo";
            }

            return [
                $item->career->name,
                'Nivel '.$item->level,
                'Mes '.$item->month_in_level,
                $item->subject->code,
                $item->subject->name,
                $item->subject->credits,
                ! empty($prereqs) ? implode(', ', $prereqs) : 'Ninguno',
            ];
        })->values()->all();

        return [
            'title' => 'Pensum y Listado de Materias por Carrera',
            'subtitle' => $career ? "{$career->code} - {$career->name}" : 'Todas las carreras registradas',
            'filename' => 'pensum_materias_'.($career ? strtolower($career->code) : 'todas'),
            'meta' => [
                'Carrera' => $career ? "{$career->code} - {$career->name}" : 'Todas las carreras',
                'Total materias en pensum' => (string) $items->count(),
            ],
            'columns' => ['Carrera', 'Nivel', 'Mes', 'Código', 'Materia', 'Créditos', 'Prerrequisitos'],
            'rows' => $rows,
            'summary' => [
                'Total materias listadas' => (string) $items->count(),
                'Total créditos' => (string) $items->sum(fn ($i) => $i->subject->credits),
            ],
        ];
    }

    public function offeringEnrolledStudents(Offering $offering, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $offering->loadMissing(['subject.faculty', 'teacher', 'semester']);
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        $enrollments = $offering->activeEnrollments()
            ->with(['student.career', 'career'])
            ->when($from, fn ($q) => $q->whereDate('enrolled_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('enrolled_at', '<=', $to))
            ->get()
            ->sortBy(fn (Enrollment $e) => $e->student->name)
            ->values();

        $rows = $enrollments->map(fn (Enrollment $e, int $i) => [
            $i + 1,
            $e->student->code ?? ('EST-'.$e->student->id),
            $e->student->name,
            $e->student->email,
            $e->career?->name ?? ($e->student->career?->name ?? '—'),
            'Intento #'.$e->attempt_number,
            $e->enrolled_at?->format('d/m/Y') ?? '—',
        ])->all();

        return [
            'title' => 'Nómina de Estudiantes Inscritos en la Oferta',
            'subtitle' => "{$offering->subject->code} - {$offering->subject->name}",
            'filename' => 'inscritos_'.strtolower($offering->subject->code).'_'.$offering->id,
            'meta' => [
                'Materia' => "{$offering->subject->code} - {$offering->subject->name}",
                'Semestre / Mes / Turno' => "{$offering->semester->code} · {$offering->monthLabel()} · {$offering->scheduleText()}",
                'Docente' => $offering->teacherLabel(),
                'Aula' => $offering->classroomLabel(),
                'Filtro fecha' => $this->rangeLabel($dateFrom, $dateTo),
            ],
            'columns' => ['#', 'Código', 'Estudiante', 'Correo', 'Carrera', 'Intento', 'Fecha Inscripción'],
            'rows' => $rows,
            'summary' => [
                'Total inscritos' => (string) $enrollments->count(),
                'Cupo disponible' => (string) max(0, $offering->max_capacity - $enrollments->count()),
            ],
        ];
    }

    public function offeringGrades(Offering $offering): array
    {
        $offering->loadMissing(['subject', 'teacher', 'semester', 'tasks']);
        $enrollments = $offering->activeEnrollments()
            ->with(['student', 'career', 'taskGrades'])
            ->get()
            ->sortBy(fn (Enrollment $e) => $e->student->name)
            ->values();

        $rows = $enrollments->map(fn (Enrollment $e) => [
            $e->student->code ?? ('EST-'.$e->student->id),
            $e->student->name,
            $e->career?->code ?? ($e->student->career?->code ?? '—'),
            'Intento #'.$e->attempt_number,
            $e->accumulatedScore().' / 100',
            $e->final_score !== null ? (string) $e->final_score : 'Pendiente cierre',
            $e->statusLabel(),
        ])->all();

        $passed = $enrollments->where('status', Enrollment::STATUS_PASSED)->count();
        $failed = $enrollments->where('status', Enrollment::STATUS_FAILED)->count();

        return [
            'title' => 'Acta de Calificaciones de la Oferta',
            'subtitle' => "{$offering->subject->code} - {$offering->subject->name}",
            'filename' => 'calificaciones_'.strtolower($offering->subject->code).'_'.$offering->id,
            'meta' => [
                'Materia' => "{$offering->subject->code} - {$offering->subject->name}",
                'Periodo' => "{$offering->semester->code} · {$offering->monthLabel()} · {$offering->scheduleText()}",
                'Docente' => $offering->teacherLabel(),
                'Estado Oferta' => $offering->statusLabel(),
            ],
            'columns' => ['Código', 'Estudiante', 'Carrera', 'Intento', 'Acumulado', 'Nota Final', 'Estado'],
            'rows' => $rows,
            'summary' => [
                'Total alumnos' => (string) $enrollments->count(),
                'Aprobados / Reprobados' => "{$passed} aprobada(s) / {$failed} reprobada(s)",
            ],
        ];
    }

    public function teacherOfferingsHistory(User $teacher, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        $offerings = Offering::where('teacher_id', $teacher->id)
            ->with(['subject', 'semester'])
            ->withCount('activeEnrollments')
            ->when($from, fn ($q) => $q->whereDate('start_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('start_date', '<=', $to))
            ->orderByDesc('semester_id')
            ->orderByDesc('month')
            ->get();

        $rows = $offerings->map(fn (Offering $o) => [
            $o->semester->code,
            $o->monthLabel(),
            $o->subject->code,
            $o->subject->name,
            $o->scheduleText(),
            $o->classroomLabel(),
            $o->start_date->format('d/m/Y').' al '.$o->end_date->format('d/m/Y'),
            "{$o->active_enrollments_count} / {$o->max_capacity}",
            $o->statusLabel(),
        ])->all();

        return [
            'title' => 'Historial de Materias Dictadas (Docente)',
            'subtitle' => $teacher->name,
            'filename' => 'historial_docente_'.($teacher->code ?? $teacher->id),
            'meta' => [
                'Docente' => $teacher->name,
                'Facultad(es)' => $teacher->assignedFaculties()->pluck('name')->implode(', ') ?: '—',
                'Rango de fechas' => $this->rangeLabel($dateFrom, $dateTo),
            ],
            'columns' => ['Semestre', 'Mes', 'Código', 'Materia', 'Horario', 'Aula', 'Fechas', 'Inscritos', 'Estado'],
            'rows' => $rows,
            'summary' => [
                'Total ofertas asignadas' => (string) $offerings->count(),
            ],
        ];
    }

    public function studentAcademicHistory(
        User $student,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?int $careerId = null,
        ?string $status = null
    ): array {
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        $enrollments = Enrollment::where('student_id', $student->id)
            ->with(['subject', 'semester', 'offering.teacher', 'career'])
            ->when($careerId, fn ($q) => $q->where('career_id', $careerId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($from, fn ($q) => $q->whereDate('enrolled_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('enrolled_at', '<=', $to))
            ->orderByDesc('semester_id')
            ->orderByDesc('enrolled_at')
            ->get();

        $rows = $enrollments->map(fn (Enrollment $e) => [
            $e->enrolled_at?->format('d/m/Y') ?? '—',
            $e->semester->code,
            $e->offering?->monthLabel() ?? '—',
            $e->career?->code ?? ($student->career?->code ?? '—'),
            $e->subject->code,
            $e->subject->name,
            '#'.$e->attempt_number,
            $e->final_score !== null ? (string) $e->final_score : ($e->status === Enrollment::STATUS_IN_PROGRESS ? $e->accumulatedScore().' (acum.)' : '—'),
            $e->statusLabel(),
        ])->all();

        $scores = $enrollments->where('status', '!=', Enrollment::STATUS_ANNULLED)->whereNotNull('final_score')->pluck('final_score');

        return [
            'title' => 'Récord e Historial Académico del Estudiante',
            'subtitle' => $student->name.' · '.$this->rangeLabel($dateFrom, $dateTo),
            'filename' => 'historial_estudiante_'.($student->code ?? $student->id),
            'meta' => [
                'Estudiante' => $student->name.($student->code ? " ({$student->code})" : ''),
                'Carrera(s)' => $student->activeCareers()->pluck('name')->implode(' + ') ?: ($student->career->name ?? '—'),
                'Rango de fechas' => $this->rangeLabel($dateFrom, $dateTo),
            ],
            'columns' => ['Fecha Inscripción', 'Semestre', 'Mes', 'Carrera', 'Código', 'Materia', 'Intento', 'Nota', 'Estado'],
            'rows' => $rows,
            'summary' => [
                'Intentos registrados' => (string) $enrollments->count(),
                'Aprobadas' => (string) $enrollments->where('status', Enrollment::STATUS_PASSED)->count(),
                'En curso' => (string) $enrollments->where('status', Enrollment::STATUS_IN_PROGRESS)->count(),
                'Promedio notas finales' => $scores->isNotEmpty() ? number_format((float) $scores->avg(), 1) : 'N/A',
            ],
        ];
    }

    private function parseDate(?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function rangeLabel(?string $dateFrom, ?string $dateTo): string
    {
        if ($dateFrom && $dateTo) {
            return Carbon::parse($dateFrom)->format('d/m/Y').' al '.Carbon::parse($dateTo)->format('d/m/Y');
        }
        if ($dateFrom) {
            return 'Desde '.Carbon::parse($dateFrom)->format('d/m/Y');
        }
        if ($dateTo) {
            return 'Hasta '.Carbon::parse($dateTo)->format('d/m/Y');
        }

        return 'Todas las fechas';
    }
}
