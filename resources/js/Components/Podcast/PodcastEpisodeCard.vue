<script setup>
import { computed, ref, watch } from "vue";

const props = defineProps({
  episodio: { type: Object, required: true },
});

// Si la miniatura (p. ej. la de YouTube) no carga, se muestra el placeholder
const imagenRota = ref(false);
watch(() => props.episodio.miniatura, () => (imagenRota.value = false));

const numeroFormateado = computed(() => String(props.episodio.numero).padStart(2, "0"));

const fecha = computed(() =>
  props.episodio.fecha
    ? new Intl.DateTimeFormat("es-CO", { day: "numeric", month: "short", year: "numeric" }).format(
        new Date(props.episodio.fecha + "T12:00:00")
      )
    : null
);
</script>

<template>
  <article
    class="group relative h-full flex flex-col bg-white rounded-[2rem] border border-slate-200/60 overflow-hidden shadow-sm hover:shadow-xl hover:shadow-slate-300/40 hover:-translate-y-1.5 transition-all duration-500"
  >
    <!-- Miniatura 16:9 limpia: nada se dibuja encima. Play y duración van en la franja de abajo. -->
    <div class="p-2 pb-0">
      <div class="relative aspect-video rounded-xl overflow-hidden bg-podcast-oscuro">
        <img
          v-if="episodio.miniatura && !imagenRota"
          :src="episodio.miniatura"
          :alt="episodio.titulo"
          loading="lazy"
          class="absolute inset-0 w-full h-full object-cover"
          @error="imagenRota = true"
        />
        <template v-else>
          <div
            class="absolute inset-0 bg-gradient-to-br from-podcast-oscuro via-podcast-oscuro to-slate-900"
          ></div>
          <div
            class="absolute inset-0 opacity-[0.08]"
            style="background-image: radial-gradient(circle at 1px 1px, white 1px, transparent 0); background-size: 24px 24px"
          ></div>
          <span
            aria-hidden="true"
            class="absolute -bottom-6 -right-2 text-[7rem] leading-none font-black text-white/[0.07] select-none"
            >{{ numeroFormateado }}</span
          >
        </template>
      </div>
    </div>

    <!-- Franja: Play decorativo (la card entera enlaza al detalle) y duración. Sin video: aviso. -->
    <div class="flex items-center justify-between gap-3 px-6 lg:px-7 pt-3">
      <span v-if="episodio.embed_url" class="inline-flex items-center gap-2.5 text-xs font-black text-podcast-oscuro">
        <span
          class="w-9 h-9 rounded-full bg-podcast-acento flex items-center justify-center transition-transform duration-500 group-hover:scale-110"
        >
          <span class="material-symbols-rounded text-2xl translate-x-[1px]" aria-hidden="true">play_arrow</span>
        </span>
        Ver episodio
      </span>
      <span v-else class="inline-flex items-center gap-2 h-9 text-xs font-bold text-slate-500">
        <span class="material-symbols-rounded text-lg" aria-hidden="true">videocam_off</span>
        Video próximamente
      </span>

      <span
        v-if="episodio.duracion && episodio.embed_url"
        class="inline-flex items-center gap-1.5 h-8 px-3 rounded-full bg-slate-100 text-slate-700 text-xs font-bold tabular-nums"
      >
        <span class="material-symbols-rounded text-base" aria-hidden="true">schedule</span>
        {{ episodio.duracion }}
      </span>
    </div>

    <div class="flex flex-col flex-1 px-6 pb-6 pt-4 lg:px-7 lg:pb-7">
      <p class="text-[11px] font-black uppercase tracking-widest text-slate-400 mb-3">
        Episodio {{ numeroFormateado }}
        <span class="mx-1.5 text-slate-300">·</span>
        <time v-if="fecha" :datetime="episodio.fecha">{{ fecha }}</time>
        <span v-else>Próximamente</span>
      </p>

      <h3 class="text-lg lg:text-xl font-bold text-slate-900 leading-snug line-clamp-2 mb-2">
        {{ episodio.titulo }}
      </h3>

      <p class="text-sm text-slate-500 mb-6">
        con <span class="font-semibold text-slate-700">{{ episodio.invitado }}</span>
      </p>

      <div
        class="h-1 w-10 rounded-full bg-slate-200 mt-auto transition-all duration-500 group-hover:w-full group-hover:bg-podcast-acento"
      ></div>
    </div>

    <!-- Toda la card enlaza al detalle público. Enlace real (no Inertia Link): el detalle trae su SEO en el HTML inicial. -->
    <a
      :href="episodio.url"
      :aria-label="`Ver episodio ${numeroFormateado}: ${episodio.titulo}`"
      class="absolute inset-0 z-20 rounded-[2rem] focus:outline-none focus-visible:ring-4 focus-visible:ring-podcast-oscuro/20"
    ></a>
  </article>
</template>
