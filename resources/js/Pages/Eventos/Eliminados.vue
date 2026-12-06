<script setup>
import { computed, ref } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import { AlertTriangle, ArchiveRestore, Calendar, Search, Trash2 } from "lucide-vue-next";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import Sidebar from "@/Components/Sidebar/Sidebar.vue";
import DashboardHeader from "@/Components/Shared/header/DashboardHeader.vue";

// Eventos eliminados (retiro lógico). Solo el super-admin llega aquí; recuperar siempre pide confirmación.
const props = defineProps({ eventos: { type: Array, default: () => [] } });

const busqueda = ref("");
const visibles = computed(() => {
  const texto = busqueda.value.trim().toLowerCase();
  return props.eventos.filter((e) => !texto || e.titulo.toLowerCase().includes(texto));
});

const headerStats = computed(() => [
  { label: "Eliminados", value: props.eventos.length, icon: "delete", color: "text-rose-500", bg: "bg-rose-50" },
]);

const fecha = (valor) => (valor ? new Date(String(valor).replace(" ", "T")).toLocaleDateString("es-CO") : "—");

const recuperar = (evento) => {
  const avisos = [];
  if (evento.faltantes.length) {
    avisos.push(`Le faltan: ${evento.faltantes.join(", ")}. Se perdieron cuando se eliminó con la versión anterior y no se recuperan aquí.`);
  }
  avisos.push(
    evento.finalizado
      ? "Su fecha ya pasó: su enlace público volverá a abrir, pero no aparecerá en la portada."
      : "Su enlace público volverá a abrir y el evento volverá a la portada si está activo."
  );
  if (window.confirm(`¿Recuperar «${evento.titulo}»?\n\n${avisos.join("\n")}`)) {
    router.post(route("eventos.restore", evento.id), {}, { preserveScroll: true });
  }
};
</script>

<template>
  <Head title="Eventos eliminados" />

  <AuthenticatedLayout>
    <Sidebar>
      <DashboardHeader title="Eventos eliminados" subtitle="Recuperación de eventos retirados" :stats="headerStats" />

      <div class="p-4 sm:p-8 max-w-[1200px] mx-auto space-y-6" data-eliminados>
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-slate-900 p-5 sm:p-8 rounded-[2rem] sm:rounded-[3rem] shadow-xl">
          <div class="flex items-center gap-4 min-w-0">
            <div class="w-12 h-12 shrink-0 bg-rose-500/20 rounded-2xl flex items-center justify-center border border-white/10">
              <Trash2 class="w-6 h-6 text-rose-300" />
            </div>
            <div class="min-w-0">
              <h2 class="text-xl sm:text-2xl font-black text-white">Eventos eliminados</h2>
              <Link :href="route('eventos.archivados')" class="text-slate-400 text-xs font-bold underline underline-offset-4 hover:text-white">
                Ver archivados
              </Link>
            </div>
          </div>
          <div class="relative w-full sm:w-80">
            <Search class="absolute left-4 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-500" />
            <input
              v-model="busqueda"
              type="text"
              placeholder="Buscar por título..."
              class="w-full pl-11 pr-4 py-3 bg-white/5 border-none rounded-full text-white placeholder:text-slate-500 focus:ring-2 focus:ring-rose-400/40"
            />
          </div>
        </div>

        <p class="rounded-2xl bg-slate-50 border border-slate-200 px-4 py-3 text-[13px] font-medium text-slate-600">
          Eliminar retira la ficha pública pero conserva los datos. Recuperar la vuelve a abrir. Los eventos eliminados con la versión anterior
          pudieron perder archivos o conferencistas: se indica en cada uno.
        </p>

        <ul v-if="visibles.length" class="space-y-4">
          <li
            v-for="evento in visibles"
            :key="evento.id"
            class="bg-white rounded-3xl border border-slate-100 shadow-sm p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center gap-4"
            data-evento-eliminado
          >
            <div class="min-w-0 flex-1 space-y-2">
              <h3 class="font-black text-slate-800 text-lg leading-tight break-words">{{ evento.titulo }}</h3>
              <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs font-bold text-slate-500">
                <span class="flex items-center gap-1"><Calendar class="w-3.5 h-3.5" /> {{ fecha(evento.fecha_hora_inicio) }} – {{ fecha(evento.fecha_hora_fin) }}</span>
                <span>{{ evento.modalidad }}</span>
                <span v-if="evento.finalizado" class="rounded-md bg-slate-800 px-2 py-0.5 text-[9px] font-black uppercase tracking-widest text-white">Finalizado</span>
                <span>Eliminado el {{ fecha(evento.deleted_at) }}</span>
              </p>
              <p v-if="evento.faltantes.length" class="flex items-start gap-2 text-xs font-bold text-amber-800" data-faltantes>
                <AlertTriangle class="w-4 h-4 mt-0.5 shrink-0" /> Faltan: {{ evento.faltantes.join(", ") }}
              </p>
            </div>
            <button
              type="button"
              class="flex items-center justify-center gap-2 px-5 py-3 rounded-2xl bg-slate-900 text-white text-xs font-black uppercase tracking-widest hover:bg-emerald-600 transition-colors"
              data-recuperar
              @click="recuperar(evento)"
            >
              <ArchiveRestore class="w-4 h-4" /> Recuperar
            </button>
          </li>
        </ul>

        <p v-else class="text-center text-slate-500 font-bold py-16" data-sin-eliminados>No hay eventos eliminados.</p>
      </div>
    </Sidebar>
  </AuthenticatedLayout>
</template>
