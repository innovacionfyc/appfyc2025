<script setup>
import { nextTick, onMounted, onUnmounted, ref } from "vue";

// Saludo de cierre 2026. Deja de mostrarse solo el 16-ene-2027 (hora de Colombia).
const FIN = new Date("2027-01-16T00:00:00-05:00");
const CLAVE = "fyc_video_cierre_2026";
// El video se sube directo al servidor (no va en el repositorio por su peso).
const VIDEO = "/videos/cierre-2026.mp4";
const POSTER = "/videos/cierre-2026.jpg";

const abierto = ref(false);
const silenciado = ref(true);
const bloqueado = ref(false);
const video = ref(null);
const botonCerrar = ref(null);

// sessionStorage puede estar bloqueado por el navegador: en ese caso se muestra igual.
const yaVisto = () => {
  try {
    return sessionStorage.getItem(CLAVE) === "1";
  } catch {
    return false;
  }
};

const marcarVisto = () => {
  try {
    sessionStorage.setItem(CLAVE, "1");
  } catch {
    /* sin almacenamiento */
  }
};

const cerrar = () => {
  video.value?.pause();
  abierto.value = false;
  marcarVisto();
};

const reproducir = () => {
  video.value
    ?.play()
    .then(() => (bloqueado.value = false))
    .catch(() => (bloqueado.value = true));
};

const activarSonido = () => {
  silenciado.value = false;
  video.value.muted = false;
  video.value.currentTime = 0;
  reproducir();
};

const teclado = (e) => {
  if (abierto.value && e.key === "Escape") cerrar();
};

onMounted(async () => {
  if (new Date() >= FIN || yaVisto()) return;

  abierto.value = true;
  document.addEventListener("keydown", teclado);
  await nextTick();
  // Los navegadores solo dejan arrancar solo un video sin sonido.
  video.value.muted = true;
  botonCerrar.value?.focus();
  reproducir();
});

onUnmounted(() => document.removeEventListener("keydown", teclado));
</script>

<template>
  <Teleport to="body">
    <div
      v-if="abierto"
      class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/85 p-4"
      role="dialog"
      aria-modal="true"
      aria-label="Video de cierre 2026 de F&C Consultores"
      @click.self="cerrar"
    >
      <div class="relative">
        <button
          ref="botonCerrar"
          type="button"
          class="absolute left-2 top-2 z-10 flex h-10 w-10 items-center justify-center rounded-full bg-black/70 text-2xl leading-none text-white ring-1 ring-white/40 hover:bg-black"
          aria-label="Cerrar video"
          @click="cerrar"
        >
          &times;
        </button>

        <video
          ref="video"
          class="block rounded-xl bg-black shadow-2xl"
          style="aspect-ratio: 9 / 16; width: min(92vw, calc(88dvh * 9 / 16))"
          :src="VIDEO"
          :poster="POSTER"
          :controls="!silenciado || bloqueado"
          autoplay
          muted
          playsinline
          preload="auto"
          @ended="cerrar"
          @error="cerrar"
        />

        <button
          v-if="silenciado"
          type="button"
          class="absolute bottom-4 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-white px-6 py-3 text-base font-semibold text-[#0B192C] shadow-lg hover:bg-gray-100"
          @click="activarSonido"
        >
          🔊 Activar sonido
        </button>
      </div>
    </div>
  </Teleport>
</template>
