<script setup>
/**
 * Franja bajo la miniatura: Play, "Destacado" y duración viven aquí para no tapar
 * textos, rostros ni logos de la imagen.
 */
defineProps({
  puedeReproducir: { type: Boolean, default: false },
  reproduciendo: { type: Boolean, default: false },
  destacado: { type: Boolean, default: false },
  duracion: { type: String, default: null },
  // Texto accesible del botón (incluye número y título del episodio)
  etiqueta: { type: String, required: true },
});

defineEmits(["reproducir"]);
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-3 px-2 pt-3 pb-1 sm:px-3">
    <template v-if="puedeReproducir">
      <button
        v-if="!reproduciendo"
        type="button"
        :aria-label="etiqueta"
        :class="destacado ? 'w-full justify-center sm:w-auto' : ''"
        class="group/play inline-flex items-center gap-3 h-12 pl-1.5 pr-5 rounded-full bg-podcast-acento text-podcast-oscuro text-sm font-black shadow-md shadow-slate-300/50 transition-all duration-300 hover:shadow-lg active:scale-95 focus:outline-none focus-visible:ring-4 focus-visible:ring-podcast-oscuro/30"
        @click="$emit('reproducir')"
      >
        <span
          class="w-9 h-9 rounded-full bg-podcast-oscuro text-podcast-acento flex items-center justify-center transition-transform duration-300 group-hover/play:scale-105"
        >
          <span class="material-symbols-rounded text-2xl translate-x-[1px]" aria-hidden="true">play_arrow</span>
        </span>
        Reproducir
      </button>
      <p v-else class="inline-flex items-center gap-2 h-12 px-2 text-sm font-bold text-podcast-oscuro">
        <span class="material-symbols-rounded text-xl" aria-hidden="true">graphic_eq</span>
        Reproduciendo
      </p>
    </template>
    <p v-else class="inline-flex items-center gap-2 h-12 px-2 text-sm font-bold text-slate-500">
      <span class="material-symbols-rounded text-xl" aria-hidden="true">videocam_off</span>
      Video no disponible
    </p>

    <!-- En el destacado, en celular: botón a lo ancho y las dos etiquetas repartidas debajo. -->
    <div
      class="flex flex-wrap items-center gap-2"
      :class="destacado ? 'w-full justify-between sm:w-auto sm:ml-auto' : 'ml-auto'"
    >
      <span
        v-if="destacado"
        class="inline-flex items-center gap-2 h-8 px-3 rounded-full border border-slate-200 text-slate-600 text-[10px] font-black uppercase tracking-widest"
      >
        <span class="w-1.5 h-1.5 rounded-full bg-podcast-acento"></span>
        Destacado
      </span>
      <span
        v-if="duracion && puedeReproducir"
        class="inline-flex items-center gap-1.5 h-8 px-3 rounded-full bg-slate-100 text-slate-700 text-xs font-bold tabular-nums"
      >
        <span class="material-symbols-rounded text-base" aria-hidden="true">schedule</span>
        <span class="sr-only">Duración:</span>
        {{ duracion }}
      </span>
    </div>
  </div>
</template>
