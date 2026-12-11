<?php

namespace App\Http\Controllers;

use App\Models\Career;
use App\Models\Faculty;
use App\Models\Offering;
use App\Services\Reports\AcademicReportBuilder;
use App\Services\Reports\ReportExportContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly AcademicReportBuilder $builder,
        private readonly ReportExportContext $exportContext,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $faculties = Faculty::orderBy('name')->get();
        $careers = Career::with('faculty')->orderBy('name')->get();
        $teacherOfferings = $user->isTeacher()
            ? Offering::where('teacher_id', $user->id)->with(['subject', 'semester'])->withCount('activeEnrollments')->orderByDesc('semester_id')->get()
            : collect();
        $studentCareers = $user->isStudent() ? $user->activeCareers() : collect();

        $availableTypes = $this->availableTypesFor($user);
        $selectedType = $request->string('type')->toString() ?: array_key_first($availableTypes);
        if (! array_key_exists($selectedType, $availableTypes)) {
            $selectedType = array_key_first($availableTypes);
        }

        $dateFrom = $request->string('date_from')->toString();
        $dateTo = $request->string('date_to')->toString();
        $facultyId = $request->integer('faculty_id') ?: null;
        $careerId = $request->integer('career_id') ?: null;
        $offeringId = $request->integer('offering_id') ?: ($teacherOfferings->first()?->id ?: null);
        $status = $request->string('status')->toString() ?: null;

        $reportData = $this->resolveReportData($request, $user, $selectedType, $offeringId);

        return view('reports.index', compact(
            'user',
            'faculties',
            'careers',
            'teacherOfferings',
            'studentCareers',
            'availableTypes',
            'selectedType',
            'dateFrom',
            'dateTo',
            'facultyId',
            'careerId',
            'offeringId',
            'status',
            'reportData'
        ));
    }

    public function preview(Request $request): JsonResponse
    {
        $user = $request->user();
        $availableTypes = $this->availableTypesFor($user);
        $type = $request->string('type')->toString() ?: array_key_first($availableTypes);
        if (! array_key_exists($type, $availableTypes)) {
            abort(403);
        }

        $reportData = $this->resolveReportData($request, $user, $type);

        return response()->json($reportData);
    }

    public function download(Request $request, string $type, string $format): Response
    {
        $user = $request->user();
        $format = strtolower($format);
        if (! in_array($format, ['pdf', 'excel'], true)) {
            abort(404);
        }

        $reportData = $this->resolveReportData($request, $user, $type);

        return $this->exportContext->resolveFormat($format)->export($reportData);
    }

    /**
     * @return array<string, array{label: string, description: string}>
     */
    private function availableTypesFor($user): array
    {
        if ($user->isAdmin()) {
            return [
                'offerings-by-date' => ['label' => 'Ofertas / Cursos por Fecha', 'description' => 'Módulos habilitados, horarios, aulas, docentes e inscritos filtrados por fecha de inicio.'],
                'enrollments-by-date' => ['label' => 'Inscripciones por Fecha', 'description' => 'Registro de inscripciones de estudiantes por fecha, carrera y estado.'],
                'tuitions-by-date' => ['label' => 'Matrículas por Fecha', 'description' => 'Matrículas semestrales activas e inactivas filtradas por fecha y carrera.'],
                'subjects-by-career' => ['label' => 'Pensum por Carrera', 'description' => 'Plan curricular de materias por nivel, mes, créditos y prerrequisitos.'],
                'activity-logs-by-date' => ['label' => 'Bitácora de Actividad', 'description' => 'Historial de acciones administrativas y académicas por rango de fechas.'],
            ];
        }

        if ($user->isTeacher()) {
            return [
                'offering-enrolled-students' => ['label' => 'Inscritos por Oferta y Fecha', 'description' => 'Nómina de alumnos inscritos con carrera y fecha de inscripción.'],
                'offering-grades' => ['label' => 'Acta de Calificaciones', 'description' => 'Notas acumuladas, notas finales y estado por oferta asignada.'],
                'teacher-history' => ['label' => 'Mis Materias Dictadas', 'description' => 'Historial de ofertas asignadas por rango de fechas.'],
            ];
        }

        return [
            'student-history' => ['label' => 'Mi Récord e Historial Académico', 'description' => 'Materias inscritas, intentos, notas y estados filtrables por fecha y carrera.'],
        ];
    }

    private function resolveReportData(Request $request, $user, string $type, ?int $defaultOfferingId = null): array
    {
        $dateFrom = $request->string('date_from')->toString() ?: null;
        $dateTo = $request->string('date_to')->toString() ?: null;
        $facultyId = $request->integer('faculty_id') ?: null;
        $careerId = $request->integer('career_id') ?: null;
        $status = $request->string('status')->toString() ?: null;

        return match ($type) {
            'offerings-by-date' => $this->adminOfferings($user, $facultyId, $dateFrom, $dateTo, $status),
            'enrollments-by-date' => $this->adminEnrollments($user, $facultyId, $careerId, $dateFrom, $dateTo, $status),
            'tuitions-by-date' => $this->adminTuitions($user, $careerId, $dateFrom, $dateTo, $status),
            'activity-logs-by-date' => $this->adminActivityLogs($user, $dateFrom, $dateTo),
            'subjects-by-career' => $this->subjectsByCareer($request, $user),
            'offering-enrolled-students' => $this->offeringEnrolledStudents($request, $user, $defaultOfferingId, $dateFrom, $dateTo),
            'offering-grades' => $this->offeringGrades($request, $user, $defaultOfferingId),
            'teacher-history' => $this->teacherHistory($user, $dateFrom, $dateTo),
            'student-history' => $this->studentHistory($user, $dateFrom, $dateTo, $careerId, $status),
            default => abort(404),
        };
    }

    private function adminOfferings($user, ?int $facultyId, ?string $dateFrom, ?string $dateTo, ?string $status): array
    {
        if (! $user->isAdmin()) {
            abort(403);
        }

        return $this->builder->offeringsByDate($facultyId, $dateFrom, $dateTo, $status);
    }

    private function adminEnrollments($user, ?int $facultyId, ?int $careerId, ?string $dateFrom, ?string $dateTo, ?string $status): array
    {
        if (! $user->isAdmin()) {
            abort(403);
        }

        return $this->builder->enrollmentsByDate($facultyId, $careerId, $dateFrom, $dateTo, $status);
    }

    private function adminTuitions($user, ?int $careerId, ?string $dateFrom, ?string $dateTo, ?string $status): array
    {
        if (! $user->isAdmin()) {
            abort(403);
        }

        return $this->builder->tuitionsByDate($careerId, $dateFrom, $dateTo, $status);
    }

    private function adminActivityLogs($user, ?string $dateFrom, ?string $dateTo): array
    {
        if (! $user->isAdmin()) {
            abort(403);
        }

        return $this->builder->activityLogsByDate($dateFrom, $dateTo);
    }

    private function subjectsByCareer(Request $request, $user): array
    {
        if (! $user->isAdmin()) {
            abort(403);
        }
        $career = $request->filled('career_id') ? Career::findOrFail($request->integer('career_id')) : null;

        return $this->builder->subjectsByCareer($career);
    }

    private function offeringEnrolledStudents(Request $request, $user, ?int $defaultOfferingId, ?string $dateFrom, ?string $dateTo): array
    {
        if (! $user->isTeacher()) {
            abort(403);
        }
        $offeringId = $request->integer('offering_id') ?: $defaultOfferingId;
        if (! $offeringId) {
            return [
                'title' => 'Nómina de Estudiantes Inscritos en la Oferta',
                'subtitle' => 'Sin ofertas asignadas',
                'filename' => 'inscritos_vacio',
                'meta' => ['Docente' => $user->name],
                'columns' => ['#', 'Código', 'Estudiante', 'Correo', 'Carrera', 'Intento', 'Fecha Inscripción'],
                'rows' => [],
                'summary' => ['Total inscritos' => '0'],
            ];
        }
        $offering = Offering::findOrFail($offeringId);
        if ((int) $offering->teacher_id !== (int) $user->id) {
            abort(403);
        }

        return $this->builder->offeringEnrolledStudents($offering, $dateFrom, $dateTo);
    }

    private function offeringGrades(Request $request, $user, ?int $defaultOfferingId): array
    {
        // Regla Sección 8: Administrador NO puede ver ni modificar notas de aula
        if (! $user->isTeacher()) {
            abort(403);
        }
        $offeringId = $request->integer('offering_id') ?: $defaultOfferingId;
        if (! $offeringId) {
            return [
                'title' => 'Acta de Calificaciones de la Oferta',
                'subtitle' => 'Sin ofertas asignadas',
                'filename' => 'calificaciones_vacio',
                'meta' => ['Docente' => $user->name],
                'columns' => ['Código', 'Estudiante', 'Carrera', 'Intento', 'Acumulado', 'Nota Final', 'Estado'],
                'rows' => [],
                'summary' => ['Total alumnos' => '0'],
            ];
        }
        $offering = Offering::findOrFail($offeringId);
        if ((int) $offering->teacher_id !== (int) $user->id) {
            abort(403);
        }

        return $this->builder->offeringGrades($offering);
    }

    private function teacherHistory($user, ?string $dateFrom, ?string $dateTo): array
    {
        if (! $user->isTeacher()) {
            abort(403);
        }

        return $this->builder->teacherOfferingsHistory($user, $dateFrom, $dateTo);
    }

    private function studentHistory($user, ?string $dateFrom, ?string $dateTo, ?int $careerId, ?string $status): array
    {
        if (! $user->isStudent()) {
            abort(403);
        }

        return $this->builder->studentAcademicHistory($user, $dateFrom, $dateTo, $careerId, $status);
    }
}
