@extends('layouts.app')

@section('title', 'Reportes Académicos')
@section('header', 'Reportes Académicos en Pantalla')

@section('content')
<div class="space-y-6">
    <!-- Selector de tipo de reporte según rol -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 print:hidden">
        <div class="text-xs font-bold uppercase tracking-wider text-slate-500 mb-2.5">Tipo de Reporte</div>
        <div class="flex flex-wrap gap-2">
            @foreach($allowedTypes as $typeKey => $typeLabel)
                <a href="{{ route('reports.index', ['report_type' => $typeKey]) }}"
                   class="px-4 py-2 rounded-lg text-xs font-bold border transition
                   {{ $reportType === $typeKey ? 'bg-[#0F2744] text-white border-[#0F2744]' : 'bg-slate-50 text-slate-700 border-slate-300 hover:border-[#1E3A5F]' }}">
                    {{ $typeLabel }}
                </a>
            @endforeach
        </div>
    </div>

    <!-- Filtros dinámicos por Fechas, Materias, Módulos, Niveles y Turnos -->
    <form method="GET" action="{{ route('reports.index') }}" class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 print:hidden">
        <input type="hidden" name="report_type" value="{{ $reportType }}">
        <div class="text-xs font-bold uppercase tracking-wider text-slate-500 mb-3">Filtros del Reporte</div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
            @if(! in_array($reportType, ['pensum', 'estudiante_pensum'], true))
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Fecha desde</label>
                    <input type="date" name="date_from" value="{{ $filters['date_from'] }}"
                           class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Fecha hasta</label>
                    <input type="date" name="date_to" value="{{ $filters['date_to'] }}"
                           class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Semestre</label>
                    <select name="semester_id" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todos los semestres</option>
                        @foreach($semesters as $sem)
                            <option value="{{ $sem->id }}" @selected($filters['semester_id'] === $sem->id)>{{ $sem->code }} ({{ $sem->periodLabel() }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Mes / Módulo</label>
                    <select name="month" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todos los meses</option>
                        @foreach(\App\Models\Semester::ALL_MONTHS as $mNum => $mName)
                            <option value="{{ $mNum }}" @selected($filters['month'] === $mNum)>{{ $mName }}</option>
                        @endforeach
                    </select>
                </div>
            @else
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Nivel (Módulo anual)</label>
                    <select name="level" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todos los niveles (1–8)</option>
                        @for($lvl = 1; $lvl <= 8; $lvl++)
                            <option value="{{ $lvl }}" @selected($filters['level'] === $lvl)>Nivel {{ $lvl }} (Año {{ ceil($lvl / 2) }})</option>
                        @endfor
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Mes dentro del Nivel</label>
                    <select name="month" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todos (1–6)</option>
                        @for($m = 1; $m <= 6; $m++)
                            <option value="{{ $m }}" @selected($filters['month'] === $m)>Mes {{ $m }}</option>
                        @endfor
                    </select>
                </div>
            @endif

            <div>
                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Materia</label>
                <select name="subject_id" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                    <option value="">Todas las materias</option>
                    @foreach($subjects as $subj)
                        <option value="{{ $subj->id }}" @selected($filters['subject_id'] === $subj->id)>{{ $subj->code }} — {{ $subj->name }}</option>
                    @endforeach
                </select>
            </div>

            @if($user->isAdmin())
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Facultad</label>
                    <select name="faculty_id" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todas las facultades</option>
                        @foreach($faculties as $fac)
                            <option value="{{ $fac->id }}" @selected($filters['faculty_id'] === $fac->id)>{{ $fac->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if($user->isAdmin() || $user->isTeacher() || ($user->isStudent() && $studentCareers->count() > 1))
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Carrera</label>
                    <select name="career_id" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        @if(! ($user->isStudent() && $reportType === 'estudiante_pensum'))
                            <option value="">Todas las carreras</option>
                        @endif
                        @foreach($user->isStudent() ? $studentCareers : $careers as $car)
                            <option value="{{ $car->id }}" @selected($filters['career_id'] === $car->id)>{{ $car->code }} — {{ $car->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if($user->isTeacher() && in_array($reportType, ['docente_inscritos', 'docente_notas'], true))
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Oferta Específica</label>
                    <select name="offering_id" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todas mis ofertas</option>
                        @foreach($teacherOfferings as $off)
                            <option value="{{ $off->id }}" @selected($filters['offering_id'] === $off->id)>{{ $off->semester->code }} · {{ $off->monthLabel() }} — {{ $off->subject->code }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if(! in_array($reportType, ['pensum', 'estudiante_pensum'], true))
                <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Turno</label>
                    <select name="shift" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todos los turnos</option>
                        @foreach(\App\Models\Career::SHIFTS as $sk => $sl)
                            <option value="{{ $sk }}" @selected($filters['shift'] === $sk)>{{ $sl }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            <div>
                <label class="block text-[11px] font-semibold text-slate-600 mb-1">Estado</label>
                <select name="status" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                    <option value="">Todos los estados</option>
                    @if(in_array($reportType, ['ofertas', 'docente_ofertas'], true))
                        <option value="habilitada" @selected($filters['status'] === 'habilitada')>Habilitada</option>
                        <option value="en_curso" @selected($filters['status'] === 'en_curso')>En curso</option>
                        <option value="cerrada" @selected($filters['status'] === 'cerrada')>Cerrada</option>
                        <option value="deshabilitada" @selected($filters['status'] === 'deshabilitada')>Deshabilitada</option>
                    @elseif($reportType !== 'pensum')
                        <option value="en_curso" @selected($filters['status'] === 'en_curso')>En curso</option>
                        <option value="aprobada" @selected($filters['status'] === 'aprobada')>Aprobada</option>
                        <option value="reprobada" @selected($filters['status'] === 'reprobada')>Reprobada</option>
                        @if($reportType !== 'estudiante_pensum')
                            <option value="anulada" @selected($filters['status'] === 'anulada')>Anulada</option>
                        @else
                            <option value="no_cursada" @selected($filters['status'] === 'no_cursada')>No cursada</option>
                        @endif
                    @endif
                </select>
            </div>
        </div>

        <div class="mt-4 pt-3 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="px-5 py-2 rounded-lg bg-[#0F2744] hover:bg-[#1E3A5F] text-white text-xs font-bold cursor-pointer">
                    Filtrar y Ver Reporte
                </button>
                <a href="{{ route('reports.index', ['report_type' => $reportType]) }}" class="px-4 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">
                    Limpiar Filtros
                </a>
            </div>
            <button type="button" onclick="window.print()" class="px-4 py-2 rounded-lg border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-semibold cursor-pointer">
                Imprimir Pantalla
            </button>
        </div>
    </form>

    <!-- Resumen KPI del reporte en vivo -->
    @if(! empty($report['summary']))
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            @foreach($report['summary'] as $card)
                @php
                    $colorClass = match($card['tone'] ?? 'navy') {
                        'emerald' => 'text-emerald-700',
                        'sky' => 'text-sky-700',
                        'amber' => 'text-amber-600',
                        'indigo' => 'text-indigo-700',
                        default => 'text-[#0F2744]',
                    };
                @endphp
                <div class="bg-white rounded-xl border border-slate-200 p-4 shadow-sm">
                    <div class="text-xs font-semibold uppercase text-slate-500">{{ $card['label'] }}</div>
                    <div class="mt-1 text-2xl font-bold {{ $colorClass }}">{{ $card['value'] }}</div>
                </div>
            @endforeach
        </div>
    @endif

    <!-- Tabla de resultados directamente en pantalla -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-5 py-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-bold text-[#0F2744] text-base">{{ $report['title'] }}</h2>
            <span class="px-3 py-1 rounded-full bg-slate-100 text-slate-700 text-xs font-bold">
                {{ count($report['rows']) }} registro(s)
            </span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left">
                <thead class="bg-slate-50 text-xs uppercase text-slate-500 border-b border-slate-200">
                    <tr>
                        @foreach($report['columns'] as $col)
                            <th class="px-4 py-3 whitespace-nowrap">{{ $col }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($report['rows'] as $row)
                        <tr class="hover:bg-slate-50">
                            @foreach($row as $idx => $cell)
                                <td class="px-4 py-3 text-xs {{ $idx === 0 ? 'font-semibold text-[#0F2744]' : 'text-slate-700' }}">
                                    {{ $cell }}
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($report['columns']) }}" class="p-10 text-center text-sm text-slate-500">
                                No se encontraron registros con los filtros seleccionados.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
