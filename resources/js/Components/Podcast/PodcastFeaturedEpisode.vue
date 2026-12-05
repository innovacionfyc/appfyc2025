<script setup>
import { computed, ref, watch } from "vue";
import PodcastLikeButton from "@/Components/Podcast/PodcastLikeButton.vue";
import PodcastBarraReproduccion from "@/Components/Podcast/PodcastBarraReproduccion.vue";

const props = defineProps({
  episodio: { type: Object, required: true },
  canalUrl: { type: String, required: true },
  // { total, activo, url } calculado en el servidor; null cuando no aplica
  reacciones: { type: Object, default: null },
});

const imagenRota = ref(false);
// El reproductor se monta dentro de la misma portada solo al pulsar Play (un único iframe, sin audio oculto).
const reproduciendo = ref(false);

watch(
  () => props.episodio.id,
  () => {
    imagenRota.value = false;
    reproduciendo.value = false;
  }
);

const numeroFormateado = computed(() => String(props.episodio.numero).padStart(2, "0"));

const srcReproductor = computed(() =>
  props.episodio.embed_url
    ? `${props.episodio.embed_url}${props.episodio.embed_url.includes("?") ? "&" : "?"}autoplay=1`
    : null
);

const reproducir = () => {
  if (props.episodio.embed_url) reproduciendo.value = true;
};

const iniciales = computed(() =>
  props.episodio.invitado
    .split(" ")
    .slice(0, 2)
    .map((p) => p[0])
    .join("")
    .toUpperCase()
);

const fecha = computed(() =>
  props.episodio.fecha
    ? new Intl.DateTimeFormat("es-CO", { day: "numeric", month: "long", year: "numeric" }).format(
        new Date(props.episodio.fecha + "T12:00:00")
      )
    : null
);
</script>

<template>
  <article
    class="group relative h-full flex flex-col bg-white rounded-[2rem] md:rounded-[2.5rem] border border-slate-200/60 shadow-xl shadow-slate-200/40 overflow-hidden"
  >
    <!-- Portada 16:9 limpia: Play, "Destacado" y duración van en la franja de abajo. -->
    <div class="p-2 sm:p-3 pb-0 sm:pb-0">
      <div class="relative aspect-video rounded-xl md:rounded-2xl bg-podcast-oscuro overflow-hidden">
        <iframe
          v-if="reproduciendo && srcReproductor"
          :src="srcReproductor"
          :title="`Reproductor: ${episodio.titulo}`"
          class="absolute inset-0 w-full h-full"
          frameborder="0"
          allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
          referrerpolicy="strict-origin-when-cross-origin"
          allowfullscreen
        ></iframe>

        <template v-else>
          <img
            v-if="episodio.miniatura && !imagenRota"
            :src="episodio.miniatura"
            :alt="episodio.titulo"
            class="absolute inset-0 w-full h-full object-cover"
            @error="imagenRota = true"
          />
          <template v-else>
            <div
              class="absolute inset-0 bg-gradient-to-br from-podcast-oscuro via-[#34424a] to-slate-900"
            ></div>
            <div
              class="absolute inset-0 opacity-[0.08]"
              style="background-image: radial-gradient(circle at 1px 1px, white 1px, transparent 0); background-size: 28px 28px"
            ></div>
            <span
              aria-hidden="true"
              class="absolute -bottom-10 -right-4 text-[12rem] lg:text-[18rem] leading-none font-black text-white/[0.06] select-none"
              >{{ numeroFormateado }}</span
            >
          </template>

          <!--
            Toda la imagen sigue reproduciendo al tocarla, sin dibujar nada encima. Para teclado y
            lectores de pantalla el control es el botón "Reproducir" de la franja.
          -->
          <button
            v-if="episodio.embed_url"
            type="button"
            tabindex="-1"
            aria-hidden="true"
            class="absolute inset-0 w-full h-full cursor-pointer rounded-xl md:rounded-2xl hover:ring-4 hover:ring-inset hover:ring-podcast-acento/70 transition-shadow"
            @click="reproducir"
          ></button>

          <div
            v-else
            class="absolute inset-0 flex flex-col items-center justify-center gap-2 px-6 text-center bg-black/30"
          >
            <span class="material-symbols-rounded text-4xl text-white/70" aria-hidden="true">videocam_off</span>
            <p class="text-white font-bold text-sm sm:text-base">Video no disponible por ahora</p>
            <a
              :href="canalUrl"
              target="_blank"
              rel="noopener noreferrer"
              class="mt-1 inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-white/10 border border-white/25 text-white text-xs font-bold hover:bg-white/20 transition-colors focus:outline-none focus-visible:ring-4 focus-visible:ring-white/30"
            >
              <span class="material-symbols-rounded text-base" aria-hidden="true">smart_display</span>
              Ir al canal
            </a>
          </div>
        </template>
      </div>

      <PodcastBarraReproduccion
        destacado
        :puede-reproducir="Boolean(episodio.embed_url)"
        :reproduciendo="reproduciendo"
        :duracion="episodio.duracion"
        :etiqueta="`Reproducir episodio ${numeroFormateado}: ${episodio.titulo}`"
        @reproducir="reproducir"
      />
    </div>

    <div class="flex flex-col flex-1 p-6 pt-5 sm:p-8 sm:pt-6 lg:p-10 lg:pt-7">
      <div class="lg:grid lg:grid-cols-12 lg:gap-10">
        <div class="lg:col-span-8">
          <p class="text-[11px] font-black uppercase tracking-widest text-slate-400 mb-3">
            Temporada {{ episodio.temporada }}
            <span class="mx-1.5 text-slate-300">·</span>
            Episodio {{ numeroFormateado }}
            <span class="mx-1.5 text-slate-300">·</span>
            <time v-if="fecha" :datetime="episodio.fecha">{{ fecha }}</time>
            <span v-else>Próximamente</span>
          </p>

          <h2
            class="text-2xl sm:text-3xl lg:text-4xl font-black text-slate-900 leading-[1.1] tracking-tight mb-4"
          >
            {{ episodio.titulo }}
          </h2>

          <p class="text-[15px] lg:text-base text-slate-600 leading-relaxed line-clamp-3">
            {{ episodio.descripcion }}
          </p>

          <!-- Mismo botón que el detalle: el estado inicial viene del servidor y el conteo es real -->
          <div v-if="reacciones?.url" class="mt-5">
            <PodcastLikeButton
              :key="episodio.id"
              :total="reacciones.total"
              :activo="reacciones.activo"
              :url="reacciones.url"
            />
          </div>
        </div>

        <div
          class="lg:col-span-4 flex flex-col sm:flex-row lg:flex-col sm:items-center lg:items-stretch justify-between lg:justify-end gap-5 mt-6 lg:mt-0 lg:border-l lg:border-slate-100 lg:pl-8"
        >
          <div class="flex items-center gap-3 min-w-0">
            <span
              class="w-11 h-11 rounded-full bg-podcast-oscuro text-white text-sm font-black flex items-center justify-center shrink-0"
            >
              {{ iniciales }}
            </span>
            <div class="min-w-0">
              <p class="text-[10px] font-black uppercase tracking-widest text-slate-400">
                Invitado
              </p>
              <p class="text-sm font-bold text-slate-900 leading-tight">
                {{ episodio.invitado }}
              </p>
              <p v-if="episodio.cargo" class="text-xs text-slate-500 leading-snug mt-0.5">
                {{ episodio.cargo }}
              </p>
            </div>
          </div>

          <!--
            Enlace real al detalle (no Inertia Link) con la misma "cajita" de BtnSecundario:
            el detalle trae sus etiquetas SEO en el HTML inicial y necesita carga completa.
          -->
          <a
            :href="episodio.url"
            class="group/btn relative shrink-0 inline-flex items-center justify-center gap-2.5 px-5 py-2.5 rounded-xl text-sm font-bold border-2 border-podcast-oscuro/20 bg-podcast-oscuro/[0.06] text-podcast-oscuro hover:bg-podcast-oscuro/[0.12] transition-all duration-300 active:scale-95 select-none focus:outline-none focus-visible:ring-4 focus-visible:ring-podcast-oscuro/20"
          >
            Ver episodio
            <span
              class="material-symbols-rounded text-[1.3em] transition-transform duration-300 group-hover/btn:translate-x-1"
              >arrow_forward</span
            >
          </a>
        </div>
      </div>
    </div>
  </article>
</template>
