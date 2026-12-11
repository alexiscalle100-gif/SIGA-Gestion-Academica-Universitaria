@extends('layouts.app')

@section('title', 'Reportes Instantáneos')
@section('header', 'Reportes Instantáneos y Exportación')

@section('content')
<div x-data="{
        type: '{{ $selectedType }}',
        dateFrom: '{{ $dateFrom }}',
        dateTo: '{{ $dateTo }}',
        facultyId: '{{ $facultyId ?? '' }}',
        careerId: '{{ $careerId ?? '' }}',
        offeringId: '{{ $offeringId ?? '' }}',
        status: '{{ $status ?? '' }}',
        search: '',
        loading: false,
        report: @js($reportData),
        queryString() {
            const p = new URLSearchParams();
            p.set('type', this.type);
            if (this.dateFrom) p.set('date_from', this.dateFrom);
            if (this.dateTo) p.set('date_to', this.dateTo);
            if (this.facultyId) p.set('faculty_id', this.facultyId);
            if (this.careerId) p.set('career_id', this.careerId);
            if (this.offeringId) p.set('offering_id', this.offeringId);
            if (this.status) p.set('status', this.status);
            return p.toString();
        },
        async refresh() {
            this.loading = true;
            try {
                const res = await fetch('{{ route('reports.preview') }}?' + this.queryString(), {
                    headers: { 'Accept': 'application/json' }
                });
                if (res.ok) {
                    this.report = await res.json();
                }
            } finally {
                this.loading = false;
            }
        },
        selectType(t) {
            this.type = t;
            this.status = '';
            this.search = '';
            this.refresh();
        },
        setPreset(preset) {
            const now = new Date();
            const pad = n => String(n).padStart(2, '0');
            const fmt = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
            if (preset === 'today') {
                this.dateFrom = fmt(now);
                this.dateTo = fmt(now);
            } else if (preset === 'week') {
                const start = new Date(now);
                start.setDate(now.getDate() - 6);
                this.dateFrom = fmt(start);
                this.dateTo = fmt(now);
            } else if (preset === 'month') {
                const start = new Date(now.getFullYear(), now.getMonth(), 1);
                const end = new Date(now.getFullYear(), now.getMonth() + 1, 0);
                this.dateFrom = fmt(start);
                this.dateTo = fmt(end);
            } else {
                this.dateFrom = '';
                this.dateTo = '';
            }
            this.refresh();
        },
        filteredRows() {
            const rows = this.report?.rows || [];
            const q = this.search.trim().toLowerCase();
            if (!q) return rows;
            return rows.filter(r => r.some(c => String(c ?? '').toLowerCase().includes(q)));
        },
        downloadUrl(format) {
            return `{{ url('/reportes') }}/${this.type}/${format}?` + this.queryString();
        }
    }" class="space-y-6">

    <!-- 1. Selector de tipo de reporte (muestra al instante al hacer clic) -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 shadow-sm">
        <div class="text-xs font-bold uppercase tracking-wider text-slate-500 mb-3">1. Selecciona el Reporte</div>
        <div class="flex flex-wrap gap-2.5">
            @foreach($availableTypes as $key => $info)
                <button type="button"
                        @click="selectType('{{ $key }}')"
                        :class="type === '{{ $key }}' ? 'bg-[#0F2744] text-white border-[#0F2744] shadow-sm' : 'bg-slate-50 text-slate-700 border-slate-300 hover:border-[#1E3A5F]'"
                        class="px-4 py-2.5 rounded-xl text-xs font-bold border transition cursor-pointer">
                    {{ $info['label'] }}
                </button>
            @endforeach
        </div>
    </div>

    <!-- 2. Filtros por fecha, unidad académica y estado (actualización instantánea sin descargar) -->
    <div class="bg-white rounded-xl border border-slate-200 p-5 shadow-sm space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="text-xs font-bold uppercase tracking-wider text-slate-500">2. Filtrar por Fecha y Criterios</div>
            <div class="flex flex-wrap gap-1.5 text-[11px]">
                <button type="button" @click="setPreset('today')" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-sky-100 text-slate-700 font-semibold cursor-pointer">Hoy</button>
                <button type="button" @click="setPreset('week')" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-sky-100 text-slate-700 font-semibold cursor-pointer">Últimos 7 días</button>
                <button type="button" @click="setPreset('month')" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-sky-100 text-slate-700 font-semibold cursor-pointer">Este mes</button>
                <button type="button" @click="setPreset('all')" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold cursor-pointer">Todas las fechas</button>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <div x-show="type !== 'subjects-by-career' && type !== 'offering-grades'">
                <label class="block text-[11px] font-bold text-slate-600 mb-1">Fecha desde</label>
                <input type="date" x-model="dateFrom" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
            </div>

            <div x-show="type !== 'subjects-by-career' && type !== 'offering-grades'">
                <label class="block text-[11px] font-bold text-slate-600 mb-1">Fecha hasta</label>
                <input type="date" x-model="dateTo" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
            </div>

            @if($user->isAdmin())
                <div x-show="type === 'offerings-by-date' || type === 'enrollments-by-date'">
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">Facultad</label>
                    <select x-model="facultyId" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todas las facultades</option>
                        @foreach($faculties as $fac)
                            <option value="{{ $fac->id }}">{{ $fac->code }} - {{ $fac->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div x-show="type === 'enrollments-by-date' || type === 'tuitions-by-date' || type === 'subjects-by-career'">
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">Carrera</label>
                    <select x-model="careerId" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todas las carreras</option>
                        @foreach($careers as $c)
                            <option value="{{ $c->id }}">{{ $c->code }} - {{ $c->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div x-show="type === 'offerings-by-date' || type === 'enrollments-by-date' || type === 'tuitions-by-date'">
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">Estado</label>
                    <select x-model="status" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todos los estados</option>
                        <template x-if="type === 'offerings-by-date'">
                            <optgroup label="Ofertas">
                                <option value="habilitada">Habilitada</option>
                                <option value="en_curso">En curso</option>
                                <option value="cerrada">Cerrada</option>
                                <option value="deshabilitada">Deshabilitada</option>
                            </optgroup>
                        </template>
                        <template x-if="type === 'enrollments-by-date'">
                            <optgroup label="Inscripciones">
                                <option value="en_curso">En curso</option>
                                <option value="aprobada">Aprobada</option>
                                <option value="reprobada">Reprobada</option>
                                <option value="anulada">Anulada</option>
                            </optgroup>
                        </template>
                        <template x-if="type === 'tuitions-by-date'">
                            <optgroup label="Matrículas">
                                <option value="activa">Activa</option>
                                <option value="inactiva">Inactiva</option>
                            </optgroup>
                        </template>
                    </select>
                </div>
            @endif

            @if($user->isTeacher())
                <div x-show="type === 'offering-enrolled-students' || type === 'offering-grades'" class="lg:col-span-2">
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">Oferta Académica</label>
                    <select x-model="offeringId" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        @forelse($teacherOfferings as $o)
                            <option value="{{ $o->id }}">{{ $o->semester->code }} · {{ $o->monthLabel() }} — {{ $o->subject->code }} ({{ $o->active_enrollments_count }} inscritos)</option>
                        @empty
                            <option value="">Sin ofertas</option>
                        @endforelse
                    </select>
                </div>
            @endif

            @if($user->isStudent())
                @if($studentCareers->count() > 1)
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 mb-1">Carrera</label>
                        <select x-model="careerId" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                            <option value="">Todas mis carreras</option>
                            @foreach($studentCareers as $sc)
                                <option value="{{ $sc->id }}">{{ $sc->code }} - {{ $sc->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">Estado</label>
                    <select x-model="status" @change="refresh()" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                        <option value="">Todos</option>
                        <option value="en_curso">En curso</option>
                        <option value="aprobada">Aprobada</option>
                        <option value="reprobada">Reprobada</option>
                        <option value="anulada">Anulada</option>
                    </select>
                </div>
            @endif

            <div class="lg:col-span-1">
                <label class="block text-[11px] font-bold text-slate-600 mb-1">Buscar en tabla</label>
                <input type="text" x-model="search" placeholder="Filtrar texto al instante..." class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
            </div>
        </div>
    </div>

    <!-- 3. Vista Previa Instantánea del Reporte -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="p-5 border-b border-slate-200 flex flex-col lg:flex-row lg:items-center justify-between gap-4 bg-slate-50/70">
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <h2 class="text-lg font-bold text-[#0F2744]" x-text="report.title"></h2>
                    <span x-show="loading" x-cloak class="px-2.5 py-0.5 rounded-full bg-sky-100 text-sky-800 text-[11px] font-bold">Actualizando...</span>
                </div>
                <p class="text-xs text-slate-500 mt-0.5" x-text="report.subtitle"></p>
                <div class="mt-2.5 flex flex-wrap gap-2">
                    <template x-for="[k, v] in Object.entries(report.meta || {})" :key="k">
                        <span class="px-2.5 py-1 rounded-lg bg-white border border-slate-200 text-[11px] text-slate-700">
                            <strong x-text="k + ':'"></strong> <span x-text="v"></span>
                        </span>
                    </template>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <button type="button" @click="window.print()"
                        class="px-3.5 py-2 rounded-lg bg-slate-700 hover:bg-slate-800 text-white text-xs font-bold cursor-pointer">
                    Imprimir
                </button>
                <a :href="downloadUrl('pdf')"
                   class="px-3.5 py-2 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold">
                    Exportar PDF
                </a>
                <a :href="downloadUrl('excel')"
                   class="px-3.5 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold">
                    Exportar Excel
                </a>
            </div>
        </div>

        <!-- Tarjetas de resumen instantáneo -->
        <div class="px-5 py-4 bg-sky-50/50 border-b border-slate-200 grid grid-cols-2 sm:grid-cols-4 gap-3"
             x-show="Object.keys(report.summary || {}).length > 0">
            <template x-for="[sk, sv] in Object.entries(report.summary || {})" :key="sk">
                <div class="bg-white rounded-lg border border-slate-200 px-3.5 py-2.5">
                    <div class="text-[11px] font-semibold uppercase text-slate-500" x-text="sk"></div>
                    <div class="text-lg font-bold text-[#0F2744] mt-0.5" x-text="sv"></div>
                </div>
            </template>
        </div>

        <!-- Tabla de resultados en vivo -->
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left">
                <thead class="bg-[#0F2744] text-white uppercase">
                    <tr>
                        <template x-for="(col, ci) in (report.columns || [])" :key="ci">
                            <th class="px-3.5 py-3 font-bold whitespace-nowrap" x-text="col"></th>
                        </template>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <template x-if="filteredRows().length === 0">
                        <tr>
                            <td :colspan="(report.columns || []).length || 1" class="p-8 text-center text-sm text-slate-500">
                                No hay registros que coincidan con las fechas o filtros seleccionados.
                            </td>
                        </tr>
                    </template>
                    <template x-for="(row, ri) in filteredRows()" :key="ri">
                        <tr class="hover:bg-slate-50">
                            <template x-for="(cell, ci) in row" :key="ci">
                                <td class="px-3.5 py-2.5 text-slate-700" :class="ci === 0 ? 'font-semibold text-[#0F2744] whitespace-nowrap' : ''" x-text="cell ?? '—'"></td>
                            </template>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="px-5 py-3 bg-slate-50 border-t border-slate-200 text-[11px] text-slate-500 flex items-center justify-between">
            <span>Mostrando <strong x-text="filteredRows().length"></strong> registro(s) en pantalla al instante.</span>
            <span>Vista en vivo · SIGA Académico</span>
        </div>
    </div>
</div>
@endsection
