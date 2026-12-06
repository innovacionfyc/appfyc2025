import { router } from "@inertiajs/vue3";

const PALABRA = "ELIMINAR";

/** Pide escribir la palabra: eliminar retira la ficha pública (los archivos y datos se conservan). */
export const confirmarEliminacion = (titulo) =>
  window.prompt(
    `Eliminar «${titulo}» retira su ficha pública (el enlace dejará de funcionar).\n` +
      "Para sacarlo de circulación conservando el enlace use «Archivar».\n\n" +
      `Escriba ${PALABRA} para continuar:`
  )?.trim() === PALABRA;

export const enviarEliminacion = (id) =>
  router.delete(route("eventos.destroy", id), { data: { confirmacion: PALABRA }, preserveScroll: true });

export const archivarEvento = (evento) => {
  if (window.confirm(`¿Archivar «${evento.titulo}»?\n\nSale de la portada y de la lista de activos. Conserva ficha pública, imágenes, folletos, conferencistas y contenidos, y se puede recuperar.`)) {
    router.patch(route("eventos.archivar", evento.id), {}, { preserveScroll: true });
  }
};

export const recuperarEvento = (evento) => {
  if (window.confirm(`¿Recuperar «${evento.titulo}» del archivo?`)) {
    router.patch(route("eventos.desarchivar", evento.id), {}, { preserveScroll: true });
  }
};
