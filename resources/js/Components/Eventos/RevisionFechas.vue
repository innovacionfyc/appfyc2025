<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { AlertTriangle, CalendarCheck, XCircle } from "lucide-vue-next";

// Resumen y advertencias de las fechas. Las reglas viven en el servidor (App\Support\Eventos\RevisionFechas).
const props = defineProps({
  eventoId: { type: Number, default: null },
  inicio: { type: String, default: "" },
  fin: { type: String, default: "" },
  modelValue: { type: String, default: "" },
});
const emit = defineEmits(["update:modelValue", "estado"]);

const revision = ref(null);
const cargando = ref(false);
const sinConexion = ref(false);
let espera = null;
let turno = 0;

const confirmado = computed(
  () => Boolean(revision.value?.confirmacion) && props.modelValue === revision.value.confirmacion
);
const puedeContinuar = computed(() => {
  if (cargando.value) return false;
  const r = revision.value;
  if (!r) return true;
  return r.errores.length === 0 && (!r.confirmacion || confirmado.value);
});
watch(puedeContinuar, (valor) => emit("estado", valor), { immediate: true });

const consultar = () => {
  clearTimeout(espera);
  const mio = ++turno;
  sinConexion.value = false;
  if (!props.inicio || !props.fin) {
    revision.value = null;
    cargando.value = false;
    return;
  }
  cargando.value = true;
  espera = setTimeout(async () => {
    try {
      const { data } = await window.axios.post(route("eventos.revisar-fechas"), {
        evento_id: props.eventoId,
        fecha_hora_inicio: props.inicio,
        fecha_hora_fin: props.fin,
      });
      // Solo vale la respuesta de las últimas fechas escritas.
      if (mio === turno) revision.value = data;
    } catch {
      if (mio === turno) {
        revision.value = null;
        sinConexion.value = true;
      }
    } finally {
      if (mio === turno) cargando.value = false;
    }
  }, 350);
};
watch(() => [props.eventoId, props.inicio, props.fin], consultar, { immediate: true });
onBeforeUnmount(() => clearTimeout(espera));
</script>

<template>
  <div class="space-y-3" aria-live="polite" data-revision-fechas>
    <p v-if="cargando" class="text-[13px] font-medium text-slate-400">Revisando las fechas…</p>
    <p v-else-if="sinConexion" class="text-[13px] font-medium text-amber-700">
      No fue posible revisar las fechas ahora. El servidor las revisará al guardar.
    </p>

    <template v-if="revision">
      <p v-if="revision.resumen" class="flex items-start gap-2 rounded-2xl bg-slate-50 border border-slate-200 px-4 py-3 text-[14px] font-bold text-slate-700" data-resumen-fechas>
        <CalendarCheck class="w-4 h-4 mt-0.5 shrink-0 text-slate-400" />
        {{ revision.resumen }}
      </p>

      <div v-if="revision.errores.length" class="rounded-2xl bg-rose-50 border border-rose-200 px-4 py-3 text-[13px] font-bold text-rose-700" role="alert" data-error-fechas>
        <p v-for="error in revision.errores" :key="error" class="flex items-start gap-2">
          <XCircle class="w-4 h-4 mt-0.5 shrink-0" /> {{ error }}
        </p>
      </div>

      <div v-if="revision.advertencias.length" class="rounded-2xl bg-amber-50 border border-amber-300 px-4 py-3 space-y-2" data-advertencias-fechas>
        <p class="flex items-center gap-2 text-[13px] font-black text-amber-900">
          <AlertTriangle class="w-4 h-4 shrink-0" /> Revise estas fechas antes de continuar
        </p>
        <ul class="list-disc pl-9 text-[13px] font-medium text-amber-900 space-y-1">
          <li v-for="a in revision.advertencias" :key="a.codigo">{{ a.mensaje }}</li>
        </ul>
        <label v-if="!revision.errores.length" class="flex items-center gap-3 pt-1 text-[13px] font-bold text-amber-950 cursor-pointer">
          <input
            type="checkbox"
            class="w-5 h-5 rounded border-amber-400 text-amber-600 focus:ring-amber-500"
            :checked="confirmado"
            @change="emit('update:modelValue', $event.target.checked ? revision.confirmacion : '')"
          />
          Revisé las fechas y confirmo que son correctas
        </label>
      </div>
    </template>
  </div>
</template>
