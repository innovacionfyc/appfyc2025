<script setup>
// Buscar un certificado VIGENTE (persona, documento, código, base o evento) para corregirlo.
import { ref } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import Sidebar from "@/Components/Sidebar/Sidebar.vue";
import DashboardHeader from "@/Components/Shared/header/DashboardHeader.vue";
import { ArrowLeft, Search, SquarePen, FlaskConical } from "lucide-vue-next";

const props = defineProps({
  filtros: { type: Object, default: () => ({ q: "" }) },
  resultados: { type: Array, default: () => [] },
  limite: { type: Number, default: 50 },
  permisos: { type: Object, required: true },
});

const q = ref(props.filtros.q ?? "");
const buscar = () => router.get(route("credential-flow.correcciones.index"), { q: q.value.trim() }, { preserveState: true, replace: true });

const formatFecha = (iso) => {
  if (!iso) return "—";
  const d = new Date(iso);
  return isNaN(d.getTime()) ? "—" : new Intl.DateTimeFormat("es-CO", { day: "numeric", month: "short", year: "numeric", timeZone: "America/Bogota" }).format(d);
};
</script>

<template>
  <Head title="Corregir certificados" />
  <AuthenticatedLayout>
    <Sidebar>
      <DashboardHeader title="Corregir certificados" subtitle="Busca el certificado vigente que necesitas corregir">
        <template #actions>
          <Link :href="route('credential-flow.index')" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-2xl bg-white border border-slate-200 text-sm font-bold text-slate-600 hover:bg-slate-50"><ArrowLeft class="w-4 h-4" /> Credential Flow</Link>
        </template>
      </DashboardHeader>

      <section class="mt-6 bg-white rounded-[2rem] border border-slate-100 shadow-sm p-5 sm:p-6 space-y-4">
        <form class="flex flex-wrap gap-2" @submit.prevent="buscar">
          <input v-model="q" type="search" minlength="3" placeholder="Nombre, documento, código del certificado, base o evento" class="min-w-0 flex-1 basis-64 rounded-2xl border border-slate-200 text-sm px-4 py-2.5" data-campo="q" />
          <button type="submit" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-primary-vinotinto text-white text-sm font-bold" data-accion="buscar"><Search class="w-4 h-4" /> Buscar</button>
        </form>
        <p class="text-[12px] font-semibold text-slate-500">
          Escribe al menos 3 caracteres. Solo aparecen certificados vigentes; los reemplazados se ven en el historial de cada certificado.
          <span v-if="!permisos.masiva">Puedes corregir un certificado a la vez.</span>
        </p>

        <p v-if="filtros.q && filtros.q.length >= 3 && !resultados.length" class="text-[13px] font-semibold text-slate-500" data-sin-resultados>No se encontró ningún certificado vigente con «{{ filtros.q }}».</p>
        <p v-if="resultados.length >= limite" class="text-[12px] font-bold text-amber-700">Se muestran los {{ limite }} más recientes: escribe algo más preciso para acotar.</p>

        <ul v-if="resultados.length" class="divide-y divide-slate-100 rounded-2xl border border-slate-100" data-resultados>
          <li v-for="r in resultados" :key="r.id" class="p-4 flex flex-wrap items-center justify-between gap-3" :data-resultado="r.id">
            <div class="min-w-0 flex-1 basis-64">
              <p class="font-bold text-slate-800 break-words">{{ r.nombre }} <span v-if="r.qa" class="ml-1 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-violet-50 text-violet-700 text-[11px] font-bold"><FlaskConical class="w-3 h-3" />QA</span></p>
              <p class="text-[12px] font-semibold text-slate-500 break-words">{{ r.documento }} · {{ r.evento }} · {{ r.fecha }}</p>
              <p class="text-[12px] font-semibold text-slate-400 break-words">Base: <Link :href="route('credential-flow.lotes.show', r.lote_id)" class="hover:underline">{{ r.lote }}</Link> · v{{ r.version }} · <span class="font-mono">{{ r.codigo }}</span> · {{ formatFecha(r.emitido_at) }}</p>
            </div>
            <Link :href="route('credential-flow.lotes.correcciones', { lote: r.lote_id, emision: [r.id] })" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-2xl bg-primary-vinotinto text-white text-[13px] font-bold" data-accion="corregir"><SquarePen class="w-4 h-4" /> Corregir certificado</Link>
          </li>
        </ul>
      </section>
    </Sidebar>
  </AuthenticatedLayout>
</template>
