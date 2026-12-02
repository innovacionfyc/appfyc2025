<script setup>
import { computed, ref, watch, onBeforeUnmount } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import Sidebar from "@/Components/Sidebar/Sidebar.vue";
import DashboardHeader from "@/Components/Shared/header/DashboardHeader.vue";
import EliminarDefinitivamenteModal from "@/Components/CredentialFlow/EliminarDefinitivamenteModal.vue";
import { Plus, Users, LayoutTemplate, CalendarDays, ChevronLeft, ChevronRight, ArrowRight, Trash2, Archive, Search, X, SearchX } from "lucide-vue-next";
import { router } from "@inertiajs/vue3";

const props = defineProps({
  lotes: { type: Object, required: true }, // paginador de Laravel: { data, current_page, last_page, total, prev_page_url, next_page_url }
  eliminadas: { type: Array, default: () => [] }, // bases eliminadas antes (ocultas), con su espacio aún ocupado
  estado: { type: String, default: "activa" }, // filtro actual por estado operativo
  estados: { type: Object, default: () => ({ activa: 0, borrador: 0, archivada: 0, prueba: 0 }) }, // conteo por estado
  estado_disponible: { type: Boolean, default: false },
  filtros: { type: Object, default: () => ({ q: "" }) }, // búsqueda vigente (la misma que está en la URL)
});

const PESTANAS = [
  { clave: "activa", rotulo: "Activas" },
  { clave: "borrador", rotulo: "Borradores" },
  { clave: "archivada", rotulo: "Archivadas" },
  { clave: "prueba", rotulo: "Pruebas internas" },
];
// Parámetros de la URL: el estado (si no es «activa») y la búsqueda (si hay). Así la búsqueda se conserva al cambiar de pestaña o de página y se recupera con la URL.
const parametros = (estado, q) => ({ ...(estado && estado !== "activa" ? { estado } : {}), ...(q ? { q } : {}) });
const filtrar = (clave) => router.get(route("credential-flow.lotes.index"), parametros(clave, props.filtros?.q ?? ""), { preserveScroll: true });

// ── Buscador: filtra en el servidor TODAS las bases mientras se escribe (250 ms después de la última tecla), sin Enter ──
const busqueda = ref(props.filtros?.q ?? "");
let temporizador = null;
const buscarAhora = (q) => {
  clearTimeout(temporizador);
  router.get(route("credential-flow.lotes.index"), parametros(props.estado, q.trim()), {
    preserveState: true, preserveScroll: true, replace: true, only: ["lotes", "estados", "filtros"],
  });
};
watch(busqueda, (q) => {
  if (q.trim() === (props.filtros?.q ?? "")) return; // nada nuevo (por ejemplo, al volver con el botón «Atrás»)
  clearTimeout(temporizador);
  temporizador = setTimeout(() => buscarAhora(q), 250);
});
// Si la búsqueda cambia desde fuera (Atrás/Adelante del navegador), el campo la refleja.
watch(() => props.filtros?.q, (q) => {
  if ((q ?? "") !== busqueda.value.trim()) busqueda.value = q ?? "";
});
const limpiarBusqueda = () => {
  busqueda.value = "";
  buscarAhora("");
};
onBeforeUnmount(() => clearTimeout(temporizador));
const buscando = computed(() => (props.filtros?.q ?? "") !== "");
// Cambiar el estado de una base solo la reordena en el listado; pide confirmación y nunca toca participantes ni certificados.
const cambiarEstado = (l, nuevo) => {
  if (!nuevo || nuevo === l.estado_operativo) return;
  if (!window.confirm(`¿Mover la base «${l.nombre}» a «${PESTANAS.find((p) => p.clave === nuevo).rotulo}»? Solo cambia dónde aparece en la lista; no se modifica ningún participante ni certificado.`)) return;
  router.put(route("credential-flow.lotes.estado", l.id), { estado: nuevo, confirmo: true }, { preserveScroll: true });
};

const headerStats = computed(() => [
  { label: "Bases", value: props.lotes.total ?? 0, icon: "groups", color: "text-primary-vinotinto", bg: "bg-primary-vinotinto/10" },
]);

const formatFecha = (iso) => {
  if (!iso) return "—";
  const d = new Date(iso);
  if (isNaN(d.getTime())) return "—";
  return new Intl.DateTimeFormat("es-CO", { day: "numeric", month: "short", year: "numeric", timeZone: "America/Bogota" }).format(d);
};

const aLiberar = ref(null);

const ir = (url) => url && router.get(url, {}, { preserveScroll: false });
</script>

<template>
  <Head title="Credential Flow · Bases de participantes" />

  <AuthenticatedLayout>
    <Sidebar>
      <nav class="mb-3 flex items-center gap-2 text-[12px] font-bold text-slate-400" aria-label="Ruta de navegación">
        <Link :href="route('credential-flow.index')" class="hover:text-primary-vinotinto transition-colors">Credential Flow</Link>
        <span>/</span>
        <span class="text-slate-600">Bases de participantes</span>
      </nav>

      <DashboardHeader title="Bases de participantes" subtitle="Las listas de personas a las que les generarás certificados" :stats="headerStats">
        <template #actions>
          <Link
            :href="route('credential-flow.eventos.index')"
            class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-white border border-slate-200 text-slate-700 text-sm font-bold hover:bg-slate-50 transition-all"
            data-accion="ver-eventos"
          >
            <CalendarDays class="w-4 h-4" />
            Eventos
          </Link>
          <Link
            :href="route('credential-flow.lotes.nuevo')"
            class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-primary-vinotinto text-white text-sm font-bold hover:opacity-90 transition-all"
            data-accion="nuevo-lote"
          >
            <Plus class="w-4 h-4" />
            Nueva base
          </Link>
        </template>
      </DashboardHeader>

      <div v-if="estado_disponible" class="mt-6 flex flex-wrap items-center gap-2" data-filtros-estado>
        <button v-for="p in PESTANAS" :key="p.clave" type="button" class="inline-flex items-center gap-2 px-4 py-2 rounded-full text-[13px] font-bold transition-all" :class="estado === p.clave ? 'bg-primary-vinotinto text-white' : 'bg-white border border-slate-200 text-slate-600 hover:bg-slate-50'" :data-filtro="p.clave" :aria-pressed="estado === p.clave" @click="filtrar(p.clave)">
          {{ p.rotulo }} <span class="text-[11px] opacity-80">{{ estados[p.clave] ?? 0 }}</span>
        </button>
        <Link :href="route('credential-flow.qa.contactos')" class="ml-auto text-[12px] font-bold text-slate-500 hover:text-primary-vinotinto underline-offset-2 hover:underline" data-accion="ver-contactos-qa">Contactos QA</Link>
      </div>

      <!-- Buscador: arriba del listado, antes de las bases -->
      <div class="mt-6 space-y-2" data-buscador-bases>
        <div class="relative">
          <Search class="w-4 h-4 text-slate-400 absolute left-4 top-1/2 -translate-y-1/2 pointer-events-none" aria-hidden="true" />
          <input
            v-model="busqueda"
            type="search"
            :maxlength="100"
            autocomplete="off"
            placeholder="Buscar por número, nombre, evento, fecha o plantilla…"
            aria-label="Buscar bases de participantes"
            class="w-full rounded-2xl border border-slate-200 bg-white pl-11 pr-12 py-3 text-sm font-semibold text-slate-700 placeholder:text-slate-400 focus:border-primary-vinotinto focus:ring-primary-vinotinto/20"
            data-campo="buscar-bases"
            @keydown.esc="limpiarBusqueda"
          />
          <button v-if="busqueda" type="button" class="absolute right-2 top-1/2 -translate-y-1/2 p-2 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-all" aria-label="Limpiar la búsqueda" data-accion="limpiar-busqueda" @click="limpiarBusqueda">
            <X class="w-4 h-4" />
          </button>
        </div>
        <p v-if="buscando" class="text-[12px] font-bold text-slate-500" role="status" aria-live="polite" data-resultados-busqueda>
          {{ lotes.total }} {{ lotes.total === 1 ? "base coincide" : "bases coinciden" }} con «{{ filtros.q }}»<span v-if="estado_disponible"> en {{ PESTANAS.find((p) => p.clave === estado)?.rotulo.toLowerCase() }}</span>.
          <span v-if="estado_disponible && lotes.total === 0 && Object.values(estados).some((n) => n > 0)">Hay coincidencias en otras pestañas (el número junto a cada una).</span>
        </p>
      </div>

      <div v-if="lotes.data.length === 0 && buscando" class="mt-6 text-center py-16 space-y-4 bg-white rounded-[2rem] border border-dashed border-slate-200" data-sin-resultados>
        <div class="w-16 h-16 bg-slate-100 rounded-3xl flex items-center justify-center mx-auto">
          <SearchX class="w-8 h-8 text-slate-400" />
        </div>
        <p class="text-slate-600 font-bold text-lg px-4 break-words">Ninguna base coincide con «{{ filtros.q }}»</p>
        <p class="text-slate-400 text-sm max-w-md mx-auto px-4">Prueba con otra palabra, el número de la base (por ejemplo #20) o revisa las otras pestañas.</p>
        <div class="pt-2 flex justify-center">
          <button type="button" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-primary-vinotinto text-white text-sm font-bold hover:opacity-90 transition-all" data-accion="limpiar-busqueda-vacia" @click="limpiarBusqueda">
            <X class="w-4 h-4" /> Limpiar la búsqueda
          </button>
        </div>
      </div>

      <div v-else-if="lotes.data.length === 0" class="mt-8 text-center py-20 space-y-4 bg-white rounded-[2rem] border border-dashed border-slate-200" data-sin-lotes>
        <div class="w-20 h-20 bg-slate-100 rounded-3xl flex items-center justify-center mx-auto">
          <Users class="w-9 h-9 text-slate-400" />
        </div>
        <p class="text-slate-600 font-bold text-lg">Aún no tienes bases de participantes</p>
        <p class="text-slate-400 text-sm max-w-md mx-auto px-4">
          Crea una base para organizar a los participantes de un evento y generar sus certificados.
        </p>
        <div class="pt-2 flex justify-center">
          <Link :href="route('credential-flow.lotes.nuevo')" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-primary-vinotinto text-white text-sm font-bold hover:opacity-90 transition-all">
            Crear primera base
          </Link>
        </div>
      </div>

      <div v-else class="mt-8 space-y-4">
        <div class="overflow-x-auto bg-white rounded-[2rem] border border-slate-100 shadow-sm">
          <table class="min-w-full text-sm" data-tabla-lotes>
            <thead class="text-[11px] uppercase tracking-wide text-slate-400 border-b border-slate-100">
              <tr>
                <th class="text-left font-black px-6 py-4">Base</th>
                <th class="text-left font-black px-4 py-4">Plantilla</th>
                <th class="text-left font-black px-4 py-4">Evento</th>
                <th class="text-left font-black px-4 py-4">Fecha</th>
                <th class="text-right font-black px-4 py-4">Participantes</th>
                <th class="text-left font-black px-4 py-4">Creado</th>
                <th v-if="estado_disponible" class="text-left font-black px-4 py-4">Estado</th>
                <th class="px-6 py-4"><span class="sr-only">Acciones</span></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="l in lotes.data" :key="l.id" class="hover:bg-slate-50/60 transition-colors">
                <td class="px-6 py-4 font-extrabold text-slate-900 break-words max-w-xs">{{ l.nombre }}</td>
                <td class="px-4 py-4 text-slate-600 font-semibold">
                  <span class="inline-flex items-center gap-1.5"><LayoutTemplate class="w-3.5 h-3.5 text-slate-400" />{{ l.plantilla ?? "—" }}</span>
                </td>
                <td class="px-4 py-4 text-slate-600 font-semibold break-words max-w-xs">{{ l.evento ?? "—" }}</td>
                <td class="px-4 py-4 text-slate-600 font-semibold">{{ l.fecha ?? "—" }}</td>
                <td class="px-4 py-4 text-right font-black text-slate-900">{{ l.participantes }}<span v-if="l.qa" class="block text-[11px] font-bold text-violet-600" :title="l.qa > (l.qa_contactos || l.qa) ? `${l.qa} pruebas internas (una por modalidad)` : undefined">+ {{ l.qa_contactos || l.qa }} QA</span></td>
                <td class="px-4 py-4 text-slate-500 font-semibold whitespace-nowrap">
                  <span class="inline-flex items-center gap-1.5"><CalendarDays class="w-3.5 h-3.5 text-slate-400" />{{ formatFecha(l.created_at) }}</span>
                </td>
                <td v-if="estado_disponible" class="px-4 py-4">
                  <select :value="l.estado_operativo" class="rounded-xl border border-slate-200 bg-white text-[12px] font-bold text-slate-600 px-2 py-1" :aria-label="`Estado de la base ${l.nombre}`" data-campo="estado-base" @change="cambiarEstado(l, $event.target.value); $event.target.value = l.estado_operativo">
                    <option v-for="p in PESTANAS" :key="p.clave" :value="p.clave">{{ p.rotulo }}</option>
                  </select>
                </td>
                <td class="px-6 py-4 text-right">
                  <Link :href="route('credential-flow.lotes.show', l.id)" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-primary-vinotinto/10 text-[12px] font-bold text-primary-vinotinto hover:bg-primary-vinotinto/20 transition-all" :aria-label="`Abrir la base ${l.nombre}`">
                    Abrir <ArrowRight class="w-3.5 h-3.5" />
                  </Link>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="lotes.last_page > 1" class="flex items-center justify-between px-2" data-paginacion>
          <button type="button" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-2xl bg-white border border-slate-200 text-sm font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40" :disabled="!lotes.prev_page_url" @click="ir(lotes.prev_page_url)">
            <ChevronLeft class="w-4 h-4" /> Anterior
          </button>
          <span class="text-[13px] font-bold text-slate-500">Página {{ lotes.current_page }} de {{ lotes.last_page }}</span>
          <button type="button" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-2xl bg-white border border-slate-200 text-sm font-bold text-slate-600 hover:bg-slate-50 disabled:opacity-40" :disabled="!lotes.next_page_url" @click="ir(lotes.next_page_url)">
            Siguiente <ChevronRight class="w-4 h-4" />
          </button>
        </div>
      </div>

      <details v-if="eliminadas.length" class="mt-10 bg-white rounded-[2rem] border border-slate-100 shadow-sm p-6" data-bases-eliminadas>
        <summary class="cursor-pointer text-sm font-extrabold text-slate-700">Bases eliminadas anteriormente ({{ eliminadas.length }})</summary>
        <p class="mt-2 text-[13px] font-medium text-slate-500">Ya no se muestran. Las que nunca emitieron certificados se pueden eliminar definitivamente para liberar espacio (descarga primero lo que quieras conservar). Las que tienen historial se conservan.</p>
        <ul class="mt-4 divide-y divide-slate-100">
          <li v-for="b in eliminadas" :key="b.id" class="flex flex-wrap items-center justify-between gap-3 py-3" :data-eliminada="b.id">
            <div class="min-w-0">
              <p class="font-extrabold text-slate-800 break-words">{{ b.nombre }}</p>
              <p class="text-[12px] font-semibold text-slate-400">{{ b.participantes }} {{ b.participantes === 1 ? "participante" : "participantes" }} · eliminada el {{ formatFecha(b.eliminada_at) }}</p>
              <p v-if="b.conservada_por_historial" class="mt-1 text-[12px] font-semibold text-slate-500 max-w-xl" data-explicacion-conservada>
                Sus certificados siguen constando como revocados cuando corresponda. Puedes crear otra base de esta capacitación.
              </p>
            </div>
            <span v-if="b.conservada_por_historial" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-slate-100 text-[12px] font-bold text-slate-600" data-conservada-por-historial>
              <Archive class="w-3.5 h-3.5" /> Conservada por historial
            </span>
            <button v-else-if="b.eliminable" type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-rose-50 text-[12px] font-bold text-rose-600 hover:bg-rose-100 transition-all" data-accion="liberar-espacio" @click="aLiberar = b">
              <Trash2 class="w-3.5 h-3.5" /> Eliminar definitivamente
            </button>
          </li>
        </ul>
      </details>
    </Sidebar>
  </AuthenticatedLayout>

  <EliminarDefinitivamenteModal :show="aLiberar !== null" tipo="base" :nombre="aLiberar?.nombre ?? ''" :resumen-url="aLiberar ? route('credential-flow.lotes.eliminacion.resumen', aLiberar.id) : ''" :eliminar-url="aLiberar ? route('credential-flow.lotes.destroy-definitivo', aLiberar.id) : ''" @close="aLiberar = null" />
</template>
