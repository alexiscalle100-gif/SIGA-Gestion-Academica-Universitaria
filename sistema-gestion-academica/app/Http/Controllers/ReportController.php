<?php

namespace App\Http\Controllers;

use App\Models\Career;
use App\Models\CurriculumItem;
use App\Models\Enrollment;
use App\Models\Faculty;
use App\Models\Offering;
use App\Models\Subject;
use App\Services\CurriculumProgressService;
use App\Services\Reports\AcademicReportBuilder;
use App\Services\Reports\ReportExportContext;
use App\Services\SemesterService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly AcademicReportBuilder $builder,
        private readonly ReportExportContext $exportContext,
        private readonly SemesterService $semesters,
        private readonly CurriculumProgressService $progressService,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $semesters = $this->semesters->allOrdered();
        $currentSemester = $this->semesters->current();
        $faculties = Faculty::orderBy('name')->get();
        $careers = Career::with('faculty')->orderBy('name')->get();
        $subjects = Subject::with('faculty')->orderBy('code')->get();

        $allowedTypes = match (true) {
            $user->isAdmin() => [
                'ofertas' => 'Ofertas y Módulos (por Fechas, Materias y Turnos)',
                'pensum' => 'Pensum y Materias por Carrera / Nivel',
                'inscripciones' => 'Inscripciones por Fechas, Materias y Carreras',
            ],
            $user->isTeacher() => [
                'docente_ofertas' => 'Mis Ofertas y Módulos por Fechas',
                'docente_inscritos' => 'Nómina de Estudiantes Inscritos',
                'docente_notas' => 'Acta y Rendimiento de Calificaciones',
            ],
            default => [
                'estudiante_historial' => 'Mi Récord y Notas por Fechas / Materias / Módulos',
                'estudiante_pensum' => 'Avance de Mi Pensum por Nivel y Prerrequisitos',
            ],
        };

        $reportType = $request->string('report_type')->toString();
        if (! array_key_exists($reportType, $allowedTypes)) {
            $reportType = array_key_first($allowedTypes);
        }

        $filters = [
            'report_type' => $reportType,
            'date_from' => $request->string('date_from')->toString() ?: null,
            'date_to' => $request->string('date_to')->toString() ?: null,
            'semester_id' => $request->integer('semester_id') ?: null,
            'month' => $request->integer('month') ?: null,
            'level' => $request->integer('level') ?: null,
            'faculty_id' => $request->integer('faculty_id') ?: null,
            'career_id' => $request->integer('career_id') ?: null,
            'subject_id' => $request->integer('subject_id') ?: null,
            'shift' => $request->string('shift')->toString() ?: null,
            'offering_id' => $request->integer('offering_id') ?: null,
            'status' => $request->string('status')->toString() ?: null,
        ];

        $teacherOfferings = $user->isTeacher()
            ? Offering::where('teacher_id', $user->id)->with(['subject', 'semester'])->orderByDesc('semester_id')->orderByDesc('month')->get()
            : collect();

        $studentCareers = $user->isStudent() ? $user->activeCareers() : collect();
        if ($user->isStudent() && $filters['career_id'] === null && $reportType === 'estudiante_pensum') {
            $filters['career_id'] = $studentCareers->first()?->id;
        }

        $report = $this->buildLiveScreenReport($user, $reportType, $filters, $studentCareers);

        return view('reports.index', compact(
            'user',
            'allowedTypes',
            'reportType',
            'filters',
            'semesters',
            'currentSemester',
            'faculties',
            'careers',
            'subjects',
            'teacherOfferings',
            'studentCareers',
            'report'
        ));
    }

    private function buildLiveScreenReport($user, string $reportType, array $filters, $studentCareers): array
    {
        return match ($reportType) {
            'ofertas' => $this->adminOfferingsReport($filters),
            'pensum' => $this->adminPensumReport($filters),
            'inscripciones' => $this->adminEnrollmentsReport($filters),
            'docente_ofertas' => $this->teacherOfferingsReport($user, $filters),
            'docente_inscritos' => $this->teacherEnrolledReport($user, $filters),
            'docente_notas' => $this->teacherGradesReport($user, $filters),
            'estudiante_pensum' => $this->studentPensumReport($user, $filters, $studentCareers),
            default => $this->studentHistoryReport($user, $filters),
        };
    }

    private function adminOfferingsReport(array $f): array
    {
        $rows = Offering::query()
            ->with(['subject.faculty', 'semester', 'teacher'])
            ->withCount('activeEnrollments')
            ->when($f['semester_id'], fn ($q, $v) => $q->where('semester_id', $v))
            ->when($f['month'], fn ($q, $v) => $q->where('month', $v))
            ->when($f['shift'], fn ($q, $v) => $q->where('shift', $v))
            ->when($f['subject_id'], fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['faculty_id'], fn ($q, $v) => $q->whereHas('subject', fn ($sq) => $sq->where('faculty_id', $v)))
            ->when($f['career_id'], fn ($q, $v) => $q->whereHas('subject.curriculumItems', fn ($cq) => $cq->where('career_id', $v)))
            ->when($f['date_from'], fn ($q, $v) => $q->whereDate('start_date', '>=', $v))
            ->when($f['date_to'], fn ($q, $v) => $q->whereDate('start_date', '<=', $v))
            ->orderByDesc('semester_id')
            ->orderBy('month')
            ->orderBy('start_date')
            ->get()
            ->filter(fn (Offering $o) => ! $f['status'] || $o->computedStatus() === $f['status'])
            ->values();

        $totalEnrolled = $rows->sum('active_enrollments_count');
        $totalCapacity = $rows->sum('max_capacity');

        return [
            'title' => 'Reporte de Ofertas Académicas por Fechas, Materias y Módulos',
            'summary' => [
                ['label' => 'Ofertas listadas', 'value' => $rows->count(), 'tone' => 'navy'],
                ['label' => 'Estudiantes inscritos', 'value' => $totalEnrolled, 'tone' => 'sky'],
                ['label' => 'Capacidad total', 'value' => $totalCapacity, 'tone' => 'emerald'],
                ['label' => 'Ocupación global', 'value' => ($totalCapacity > 0 ? round(($totalEnrolled / $totalCapacity) * 100, 1) : 0).'%', 'tone' => 'indigo'],
            ],
            'columns' => ['Semestre', 'Mes / Módulo', 'Fechas', 'Materia', 'Facultad', 'Turno / Horario', 'Docente / Aula', 'Inscritos', 'Estado'],
            'rows' => $rows->map(fn (Offering $o) => [
                $o->semester->code,
                $o->monthLabel(),
                $o->start_date->format('d/m/Y').' al '.$o->end_date->format('d/m/Y'),
                $o->subject->code.' — '.$o->subject->name,
                $o->subject->faculty->name,
                $o->scheduleText(),
                $o->teacherLabel().' · '.$o->classroomLabel(),
                "{$o->active_enrollments_count} / {$o->max_capacity}",
                $o->statusLabel(),
            ])->all(),
        ];
    }

    private function adminPensumReport(array $f): array
    {
        $items = CurriculumItem::query()
            ->with(['career.faculty', 'subject', 'prerequisites'])
            ->when($f['faculty_id'], fn ($q, $v) => $q->whereHas('career', fn ($cq) => $cq->where('faculty_id', $v)))
            ->when($f['career_id'], fn ($q, $v) => $q->where('career_id', $v))
            ->when($f['subject_id'], fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['level'], fn ($q, $v) => $q->where('level', $v))
            ->when($f['month'], fn ($q, $v) => $q->where('month_in_level', $v))
            ->orderBy('career_id')
            ->orderBy('level')
            ->orderBy('month_in_level')
            ->get();

        return [
            'title' => 'Reporte de Pensum y Materias por Carrera, Nivel y Módulo',
            'summary' => [
                ['label' => 'Módulos listados', 'value' => $items->count(), 'tone' => 'navy'],
                ['label' => 'Carreras incluidas', 'value' => $items->pluck('career_id')->unique()->count(), 'tone' => 'sky'],
                ['label' => 'Total créditos', 'value' => $items->sum(fn ($i) => $i->subject->credits), 'tone' => 'emerald'],
                ['label' => 'Electivas', 'value' => $items->where('is_elective', true)->count(), 'tone' => 'indigo'],
            ],
            'columns' => ['Carrera', 'Facultad', 'Nivel (Módulo)', 'Mes en Nivel', 'Código', 'Materia', 'Créditos', 'Prerrequisitos'],
            'rows' => $items->map(function (CurriculumItem $item) {
                $prereqs = $item->prerequisites->map(fn ($p) => "{$p->code} ({$p->name})")->all();
                if ($item->requires_full_level) {
                    array_unshift($prereqs, "Nivel {$item->requires_full_level} completo");
                }

                return [
                    $item->career->code.' — '.$item->career->name,
                    $item->career->faculty->code,
                    'Nivel '.$item->level.' (Año '.ceil($item->level / 2).')',
                    'Mes '.$item->month_in_level,
                    $item->subject->code,
                    $item->subject->name,
                    $item->subject->credits.' cr.',
                    ! empty($prereqs) ? implode(', ', $prereqs) : 'Sin prerrequisitos',
                ];
            })->all(),
        ];
    }

    private function adminEnrollmentsReport(array $f): array
    {
        $enrollments = Enrollment::query()
            ->with(['student', 'career.faculty', 'subject', 'semester', 'offering'])
            ->when($f['semester_id'], fn ($q, $v) => $q->where('semester_id', $v))
            ->when($f['career_id'], fn ($q, $v) => $q->where('career_id', $v))
            ->when($f['subject_id'], fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['status'], fn ($q, $v) => $q->where('status', $v))
            ->when($f['month'], fn ($q, $v) => $q->whereHas('offering', fn ($oq) => $oq->where('month', $v)))
            ->when($f['shift'], fn ($q, $v) => $q->whereHas('offering', fn ($oq) => $oq->where('shift', $v)))
            ->when($f['date_from'], fn ($q, $v) => $q->whereDate('enrolled_at', '>=', $v))
            ->when($f['date_to'], fn ($q, $v) => $q->whereDate('enrolled_at', '<=', $v))
            ->orderByDesc('enrolled_at')
            ->get();

        return [
            'title' => 'Reporte de Inscripciones por Fechas, Materias y Carreras',
            'summary' => [
                ['label' => 'Total inscripciones', 'value' => $enrollments->count(), 'tone' => 'navy'],
                ['label' => 'En curso', 'value' => $enrollments->where('status', Enrollment::STATUS_IN_PROGRESS)->count(), 'tone' => 'sky'],
                ['label' => 'Aprobadas', 'value' => $enrollments->where('status', Enrollment::STATUS_PASSED)->count(), 'tone' => 'emerald'],
                ['label' => 'Reprobadas / Anul.', 'value' => $enrollments->whereIn('status', [Enrollment::STATUS_FAILED, Enrollment::STATUS_ANNULLED])->count(), 'tone' => 'amber'],
            ],
            'columns' => ['Fecha Inscripción', 'Semestre / Mes', 'Estudiante', 'Carrera / Facultad', 'Materia', 'Turno', 'Intento', 'Estado'],
            'rows' => $enrollments->map(fn (Enrollment $e) => [
                $e->enrolled_at?->format('d/m/Y H:i') ?? '—',
                $e->semester->code.' · '.($e->offering?->monthLabel() ?? '—'),
                $e->student->name.' ('.$e->student->code.')',
                ($e->career?->name ?? '—').' ('.($e->career?->faculty?->code ?? '—').')',
                $e->subject->code.' — '.$e->subject->name,
                $e->offering?->shiftLabel() ?? '—',
                '#'.$e->attempt_number,
                $e->statusLabel(),
            ])->all(),
        ];
    }

    private function teacherOfferingsReport($teacher, array $f): array
    {
        $rows = Offering::query()
            ->where('teacher_id', $teacher->id)
            ->with(['subject.faculty', 'semester'])
            ->withCount('activeEnrollments')
            ->when($f['semester_id'], fn ($q, $v) => $q->where('semester_id', $v))
            ->when($f['month'], fn ($q, $v) => $q->where('month', $v))
            ->when($f['shift'], fn ($q, $v) => $q->where('shift', $v))
            ->when($f['subject_id'], fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['date_from'], fn ($q, $v) => $q->whereDate('start_date', '>=', $v))
            ->when($f['date_to'], fn ($q, $v) => $q->whereDate('start_date', '<=', $v))
            ->orderByDesc('semester_id')
            ->orderByDesc('month')
            ->get()
            ->filter(fn (Offering $o) => ! $f['status'] || $o->computedStatus() === $f['status'])
            ->values();

        return [
            'title' => 'Mis Ofertas y Módulos Dictados por Fechas y Turno',
            'summary' => [
                ['label' => 'Ofertas asignadas', 'value' => $rows->count(), 'tone' => 'navy'],
                ['label' => 'Total alumnos', 'value' => $rows->sum('active_enrollments_count'), 'tone' => 'sky'],
                ['label' => 'Cerradas', 'value' => $rows->filter->isManuallyClosed()->count(), 'tone' => 'emerald'],
                ['label' => 'Activas / En curso', 'value' => $rows->filter(fn ($o) => ! $o->isManuallyClosed() && ! $o->is_disabled)->count(), 'tone' => 'indigo'],
            ],
            'columns' => ['Semestre', 'Mes / Módulo', 'Fechas', 'Materia', 'Turno / Horario', 'Aula', 'Inscritos', 'Estado'],
            'rows' => $rows->map(fn (Offering $o) => [
                $o->semester->code,
                $o->monthLabel(),
                $o->start_date->format('d/m/Y').' al '.$o->end_date->format('d/m/Y'),
                $o->subject->code.' — '.$o->subject->name,
                $o->scheduleText(),
                $o->classroomLabel(),
                "{$o->active_enrollments_count} / {$o->max_capacity}",
                $o->statusLabel(),
            ])->all(),
        ];
    }

    private function teacherEnrolledReport($teacher, array $f): array
    {
        $enrollments = Enrollment::query()
            ->whereHas('offering', function ($oq) use ($teacher, $f) {
                $oq->where('teacher_id', $teacher->id)
                    ->when($f['offering_id'], fn ($q, $v) => $q->where('id', $v))
                    ->when($f['semester_id'], fn ($q, $v) => $q->where('semester_id', $v))
                    ->when($f['month'], fn ($q, $v) => $q->where('month', $v))
                    ->when($f['shift'], fn ($q, $v) => $q->where('shift', $v))
                    ->when($f['date_from'], fn ($q, $v) => $q->whereDate('start_date', '>=', $v))
                    ->when($f['date_to'], fn ($q, $v) => $q->whereDate('start_date', '<=', $v));
            })
            ->where('status', '!=', Enrollment::STATUS_ANNULLED)
            ->with(['student', 'career.faculty', 'subject', 'offering.semester'])
            ->when($f['subject_id'], fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['career_id'], fn ($q, $v) => $q->where('career_id', $v))
            ->orderByDesc('enrolled_at')
            ->get();

        return [
            'title' => 'Nómina de Estudiantes Inscritos en Mis Materias',
            'summary' => [
                ['label' => 'Total inscritos', 'value' => $enrollments->count(), 'tone' => 'navy'],
                ['label' => 'Carreras distintas', 'value' => $enrollments->pluck('career_id')->filter()->unique()->count(), 'tone' => 'sky'],
                ['label' => 'En curso', 'value' => $enrollments->where('status', Enrollment::STATUS_IN_PROGRESS)->count(), 'tone' => 'emerald'],
                ['label' => 'Cerradas', 'value' => $enrollments->whereIn('status', [Enrollment::STATUS_PASSED, Enrollment::STATUS_FAILED])->count(), 'tone' => 'indigo'],
            ],
            'columns' => ['Código', 'Estudiante', 'Correo', 'Carrera / Facultad', 'Materia', 'Semestre / Mes', 'Turno', 'Intento', 'Fecha Insc.'],
            'rows' => $enrollments->map(fn (Enrollment $e) => [
                $e->student->code ?? '—',
                $e->student->name,
                $e->student->email,
                ($e->career?->name ?? $e->student->career?->name ?? '—').' ('.($e->career?->faculty?->code ?? '—').')',
                $e->subject->code.' — '.$e->subject->name,
                $e->offering->semester->code.' · '.$e->offering->monthLabel(),
                $e->offering->shiftLabel(),
                '#'.$e->attempt_number,
                $e->enrolled_at?->format('d/m/Y') ?? '—',
            ])->all(),
        ];
    }

    private function teacherGradesReport($teacher, array $f): array
    {
        $enrollments = Enrollment::query()
            ->whereHas('offering', function ($oq) use ($teacher, $f) {
                $oq->where('teacher_id', $teacher->id)
                    ->when($f['offering_id'], fn ($q, $v) => $q->where('id', $v))
                    ->when($f['semester_id'], fn ($q, $v) => $q->where('semester_id', $v))
                    ->when($f['month'], fn ($q, $v) => $q->where('month', $v))
                    ->when($f['shift'], fn ($q, $v) => $q->where('shift', $v))
                    ->when($f['date_from'], fn ($q, $v) => $q->whereDate('start_date', '>=', $v))
                    ->when($f['date_to'], fn ($q, $v) => $q->whereDate('start_date', '<=', $v));
            })
            ->where('status', '!=', Enrollment::STATUS_ANNULLED)
            ->with(['student', 'career', 'subject', 'offering.semester', 'taskGrades'])
            ->when($f['subject_id'], fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['career_id'], fn ($q, $v) => $q->where('career_id', $v))
            ->when($f['status'], fn ($q, $v) => $q->where('status', $v))
            ->orderByDesc('semester_id')
            ->get();

        $scores = $enrollments->whereNotNull('final_score')->pluck('final_score');

        return [
            'title' => 'Acta y Rendimiento de Calificaciones (Mis Ofertas)',
            'summary' => [
                ['label' => 'Evaluados', 'value' => $enrollments->count(), 'tone' => 'navy'],
                ['label' => 'Aprobados (≥51)', 'value' => $enrollments->where('status', Enrollment::STATUS_PASSED)->count(), 'tone' => 'emerald'],
                ['label' => 'Reprobados (<51)', 'value' => $enrollments->where('status', Enrollment::STATUS_FAILED)->count(), 'tone' => 'amber'],
                ['label' => 'Promedio Final', 'value' => $scores->isNotEmpty() ? round((float) $scores->avg(), 1) : 'N/A', 'tone' => 'sky'],
            ],
            'columns' => ['Código', 'Estudiante', 'Carrera', 'Materia', 'Semestre / Mes', 'Intento', 'Acumulado', 'Nota Final', 'Estado'],
            'rows' => $enrollments->map(fn (Enrollment $e) => [
                $e->student->code ?? '—',
                $e->student->name,
                $e->career?->code ?? '—',
                $e->subject->code.' — '.$e->subject->name,
                $e->offering->semester->code.' · '.$e->offering->monthLabel(),
                '#'.$e->attempt_number,
                $e->accumulatedScore().' / 100',
                $e->final_score !== null ? (string) $e->final_score : 'Pendiente cierre',
                $e->statusLabel(),
            ])->all(),
        ];
    }

    private function studentHistoryReport($student, array $f): array
    {
        $enrollments = Enrollment::query()
            ->where('student_id', $student->id)
            ->with(['subject', 'semester', 'career.faculty', 'offering.teacher', 'taskGrades'])
            ->when($f['semester_id'], fn ($q, $v) => $q->where('semester_id', $v))
            ->when($f['career_id'], fn ($q, $v) => $q->where('career_id', $v))
            ->when($f['subject_id'], fn ($q, $v) => $q->where('subject_id', $v))
            ->when($f['status'], fn ($q, $v) => $q->where('status', $v))
            ->when($f['month'], fn ($q, $v) => $q->whereHas('offering', fn ($oq) => $oq->where('month', $v)))
            ->when($f['shift'], fn ($q, $v) => $q->whereHas('offering', fn ($oq) => $oq->where('shift', $v)))
            ->when($f['date_from'], fn ($q, $v) => $q->whereHas('offering', fn ($oq) => $oq->whereDate('start_date', '>=', $v)))
            ->when($f['date_to'], fn ($q, $v) => $q->whereHas('offering', fn ($oq) => $oq->whereDate('start_date', '<=', $v)))
            ->orderByDesc('semester_id')
            ->orderByDesc('attempt_number')
            ->get();

        $scores = $enrollments->where('status', '!=', Enrollment::STATUS_ANNULLED)->whereNotNull('final_score')->pluck('final_score');

        return [
            'title' => 'Mi Récord Académico por Fechas, Materias y Módulos',
            'summary' => [
                ['label' => 'Intentos listados', 'value' => $enrollments->count(), 'tone' => 'navy'],
                ['label' => 'Aprobadas', 'value' => $enrollments->where('status', Enrollment::STATUS_PASSED)->count(), 'tone' => 'emerald'],
                ['label' => 'En curso', 'value' => $enrollments->where('status', Enrollment::STATUS_IN_PROGRESS)->count(), 'tone' => 'sky'],
                ['label' => 'Promedio final', 'value' => $scores->isNotEmpty() ? round((float) $scores->avg(), 1) : 'N/A', 'tone' => 'indigo'],
            ],
            'columns' => ['Semestre / Mes', 'Fechas Módulo', 'Carrera', 'Materia', 'Docente', 'Turno', 'Intento', 'Nota', 'Estado'],
            'rows' => $enrollments->map(fn (Enrollment $e) => [
                $e->semester->code.' · '.($e->offering?->monthLabel() ?? '—'),
                $e->offering ? ($e->offering->start_date->format('d/m/Y').' - '.$e->offering->end_date->format('d/m/Y')) : '—',
                $e->career?->code ?? '—',
                $e->subject->code.' — '.$e->subject->name,
                $e->offering?->teacherLabel() ?? '—',
                $e->offering?->shiftLabel() ?? '—',
                '#'.$e->attempt_number,
                $e->final_score !== null ? (string) $e->final_score : ($e->status === Enrollment::STATUS_IN_PROGRESS ? $e->accumulatedScore().' (acum.)' : '—'),
                $e->statusLabel(),
            ])->all(),
        ];
    }

    private function studentPensumReport($student, array $f, $studentCareers): array
    {
        $selectedCareer = $studentCareers->firstWhere('id', $f['career_id']) ?? $studentCareers->first();
        if (! $selectedCareer) {
            return [
                'title' => 'Avance de Pensum por Nivel y Módulo',
                'summary' => [],
                'columns' => ['Nivel', 'Mes', 'Código', 'Materia', 'Prerrequisitos', 'Estado', 'Nota'],
                'rows' => [],
            ];
        }

        $progress = $this->progressService->buildCareerProgress($student, $selectedCareer);
        $rows = [];
        foreach ($progress['levels'] as $level => $levelRows) {
            if ($f['level'] && (int) $level !== (int) $f['level']) {
                continue;
            }
            foreach ($levelRows as $r) {
                if ($f['month'] && (int) $r['item']->month_in_level !== (int) $f['month']) {
                    continue;
                }
                if ($f['subject_id'] && (int) $r['subject']->id !== (int) $f['subject_id']) {
                    continue;
                }
                if ($f['status'] && $r['status'] !== $f['status']) {
                    continue;
                }
                $prereqs = $r['item']->prerequisites->map(fn ($p) => $p->code)->all();
                if ($r['item']->requires_full_level) {
                    array_unshift($prereqs, 'Nivel '.$r['item']->requires_full_level.' completo');
                }
                $rows[] = [
                    'Nivel '.$level,
                    'Mes '.$r['item']->month_in_level,
                    $r['subject']->code,
                    $r['subject']->name,
                    ! empty($prereqs) ? implode(', ', $prereqs) : 'Ninguno',
                    match ($r['status']) {
                        'aprobada' => 'Aprobada',
                        'reprobada' => 'Reprobada',
                        'en_curso' => 'En curso',
                        default => 'No cursada',
                    },
                    $r['latest_enrollment']?->final_score !== null ? (string) $r['latest_enrollment']->final_score : '—',
                ];
            }
        }

        $sum = $progress['summary'];

        return [
            'title' => "Avance de Pensum: {$selectedCareer->name} ({$selectedCareer->faculty->name})",
            'summary' => [
                ['label' => 'Avance general', 'value' => $sum['percent'].'%', 'tone' => 'navy'],
                ['label' => 'Aprobadas', 'value' => $sum['aprobada'].' / '.$sum['total'], 'tone' => 'emerald'],
                ['label' => 'En curso', 'value' => $sum['en_curso'], 'tone' => 'sky'],
                ['label' => 'Créditos aprobados', 'value' => $sum['credits_approved'].' / '.$sum['credits_total'], 'tone' => 'indigo'],
            ],
            'columns' => ['Nivel', 'Mes', 'Código', 'Materia', 'Prerrequisitos', 'Estado', 'Nota Final'],
            'rows' => $rows,
        ];
    }

    public function download(Request $request, string $type, string $format): Response
    {
        $user = $request->user();
        $format = strtolower($format);
        if (! in_array($format, ['pdf', 'excel'], true)) {
            abort(404);
        }

        $reportData = match ($type) {
            'subjects-by-career' => $this->subjectsByCareer($request, $user),
            'offering-enrolled-students' => $this->offeringEnrolledStudents($request, $user),
            'offering-grades' => $this->offeringGrades($request, $user),
            'teacher-history' => $this->teacherHistory($user),
            'student-history' => $this->studentHistory($user),
            default => abort(404),
        };

        return $this->exportContext->resolveFormat($format)->export($reportData);
    }

    private function subjectsByCareer(Request $request, $user): array
    {
        if (! $user->isAdmin()) {
            abort(403);
        }
        $career = $request->filled('career_id') ? Career::findOrFail($request->integer('career_id')) : null;

        return $this->builder->subjectsByCareer($career);
    }

    private function offeringEnrolledStudents(Request $request, $user): array
    {
        if (! $user->isTeacher()) {
            abort(403);
        }
        $offering = Offering::findOrFail($request->integer('offering_id'));
        if ((int) $offering->teacher_id !== (int) $user->id) {
            abort(403);
        }

        return $this->builder->offeringEnrolledStudents($offering);
    }

    private function offeringGrades(Request $request, $user): array
    {
        if (! $user->isTeacher()) {
            abort(403);
        }
        $offering = Offering::findOrFail($request->integer('offering_id'));
        if ((int) $offering->teacher_id !== (int) $user->id) {
            abort(403);
        }

        return $this->builder->offeringGrades($offering);
    }

    private function teacherHistory($user): array
    {
        if (! $user->isTeacher()) {
            abort(403);
        }

        return $this->builder->teacherOfferingsHistory($user);
    }

    private function studentHistory($user): array
    {
        if (! $user->isStudent()) {
            abort(403);
        }

        return $this->builder->studentAcademicHistory($user);
    }
}
