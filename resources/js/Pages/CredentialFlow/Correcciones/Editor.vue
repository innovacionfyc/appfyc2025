<script setup>
// Editor de certificados emitidos de UNA base: elegir certificados → elegir qué corregir → revisar antes/después y el PDF → confirmar → descargar.
// Revisar y ver los PDF no escriben nada. Nada de esto envía correos.
import { ref, computed, watch, onBeforeUnmount } from "vue";
import { Head, Link } from "@inertiajs/vue3";
import axios from "axios";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import Sidebar from "@/Components/Sidebar/Sidebar.vue";
import DashboardHeader from "@/Components/Shared/header/DashboardHeader.vue";
import { useEmisiones } from "@/Composables/CredentialFlow/useEmisiones";
import { useDescargaPdf } from "@/Composables/CredentialFlow/useDescargaPdf";
import { ArrowLeft, Search, Loader2, CircleAlert, CircleCheck, Eye, FileDown, Archive, History, RotateCcw, FlaskConical, X } from "lucide-vue-next";

const props = defineProps({
  lote: { type: Object, required: true },
  certificados: { type: Array, required: true },
  preseleccion: { type: Array, default: () => [] },
  campos: { type: Array, required: true },
  permisos: { type: Object, required: true },
  limites: { type: Object, required: true },
});

const { enCurso, error, ejecutar } = useEmisiones();
const { generando, error: errorDescarga, descargar } = useDescargaPdf();

// ── 1. Selección ──────────────────────────────────────────────────────────────
const seleccion = ref(new Set(props.preseleccion.filter((id) => props.certificados.some((c) => c.id === id))));
const filtro = ref("todos");
const texto = ref("");
const incluirQa = ref(false);

const FILTROS = computed(() => [
  { clave: "todos", rotulo: "Todos" },
  { clave: "oficiales", rotulo: "Oficiales" },
  { clave: "virtuales", rotulo: "Virtuales" },
  { clave: "presenciales", rotulo: "Presenciales" },
  ...(props.permisos.masiva && props.certificados.some((c) => c.qa) ? [{ clave: "qa", rotulo: "Pruebas internas (QA)" }] : []),
]);

const visibles = computed(() => {
  const q = texto.value.trim().toLowerCase();
  return props.certificados.filter((c) => {
    if (filtro.value === "oficiales" && c.qa) return false;
    if (filtro.value === "qa" && !c.qa) return false;
    if (filtro.value === "virtuales" && (c.qa || !c.virtual)) return false;
    if (filtro.value === "presenciales" && (c.qa || c.virtual)) return false;
    if (filtro.value === "todos" && c.qa && !props.permisos.masiva) return false;
    if (!q) return true;
    return [c.nombre, c.documento, c.codigo].some((v) => String(v ?? "").toLowerCase().includes(q));
  });
});
const seleccionados = computed(() => props.certificados.filter((c) => seleccion.value.has(c.id)));
const unico = computed(() => (seleccionados.value.length === 1 ? seleccionados.value[0] : null));

function alternar(c) {
  const s = new Set(props.permisos.masiva ? seleccion.value : []);
  if (seleccion.value.has(c.id)) s.delete(c.id);
  else s.add(c.id);
  seleccion.value = s;
}
function seleccionarVisibles() {
  seleccion.value = new Set([...seleccion.value, ...visibles.value.map((c) => c.id)]);
}
function limpiarSeleccion() {
  seleccion.value = new Set();
}

// ── 2. Qué corregir ───────────────────────────────────────────────────────────
const cambios = ref(Object.fromEntries(props.campos.map((c) => [c.campo, { activo: false, modo: "valor", valor: "" }])));
const comunes = computed(() => props.lote.datos_comunes ?? {});

function valorActual(campo) {
  const c = unico.value;
  if (!c) return comunes.value[campo] ?? "";
  return c.impreso?.[campo] ?? c.propios?.[campo] ?? comunes.value[campo] ?? "";
}
function campoDeshabilitado(c) {
  if (c.identidad && seleccionados.value.length > 1) return "El nombre y el documento se corrigen de una persona a la vez.";
  if (c.campo === "documento" && !props.permisos.documento) return "Cambiar el documento es solo para un super-administrador.";
  return null;
}
function activar(c) {
  const f = cambios.value[c.campo];
  if (f.activo && f.valor === "") f.valor = valorActual(c.campo);
}

const tocaIdentidad = computed(() => props.campos.some((c) => c.identidad && cambios.value[c.campo].activo));
const cuerpoCambios = computed(() => {
  const salida = {};
  for (const c of props.campos) {
    const f = cambios.value[c.campo];
    if (!f.activo || campoDeshabilitado(c)) continue;
    salida[c.campo] = f.modo === "restaurar" ? { restaurar: true } : { valor: f.valor };
  }
  return salida;
});
const puedeRevisar = computed(() => seleccionados.value.length > 0 && Object.keys(cuerpoCambios.value).length > 0);

// ── 3. Plan (antes / después) ─────────────────────────────────────────────────
const plan = ref(null);
const operacion = ref(null);
const vistaPreviaVista = ref(false);
const cuerpoBase = () => ({ emisiones: [...seleccion.value], cambios: cuerpoCambios.value, incluir_qa: incluirQa.value });

async function revisar() {
  resultado.value = null;
  const r = await ejecutar("plan", route("credential-flow.lotes.correcciones.plan", props.lote.id), cuerpoBase());
  if (!r) return;
  plan.value = r.plan;
  operacion.value = r.operacion;
  vistaPreviaVista.value = false;
  cerrarComparacion();
}
// Cualquier cambio en la selección o en los datos invalida la revisión: hay que volver a revisar.
watch([seleccion, cuerpoCambios, incluirQa], () => {
  plan.value = null;
  vistaPreviaVista.value = false;
}, { deep: true });

const aCorregir = computed(() => plan.value?.certificados.filter((c) => c.estado === "corregir") ?? []);
const ESTADOS = {
  corregir: { rotulo: "Se reemplaza", clase: "bg-primary-vinotinto/10 text-primary-vinotinto" },
  sin_cambios: { rotulo: "Sin cambios", clase: "bg-slate-100 text-slate-600" },
  excluido: { rotulo: "Fuera", clase: "bg-slate-100 text-slate-500" },
  bloqueado: { rotulo: "Bloqueado", clase: "bg-rose-50 text-rose-700" },
};

// ── Vista previa: PDF anterior y propuesto lado a lado ────────────────────────
const comparacion = ref(null); // { emisionId, nombre, anterior, propuesto, cargando, error }
async function comparar(item) {
  cerrarComparacion();
  comparacion.value = { emisionId: item.emision_id, nombre: item.nombre, anterior: route("credential-flow.lotes.correcciones.anterior", [props.lote.id, item.emision_id]), propuesto: null, cargando: true, error: null };
  try {
    const { data } = await axios.post(route("credential-flow.lotes.correcciones.propuesto", props.lote.id), { ...cuerpoBase(), emision_id: item.emision_id, huella: plan.value.huella }, { responseType: "blob" });
    comparacion.value.propuesto = URL.createObjectURL(data);
    vistaPreviaVista.value = true;
  } catch (e) {
    let mensaje = "No se pudo generar la vista previa.";
    try {
      mensaje = JSON.parse(await e.response.data.text())?.error?.message ?? mensaje;
    } catch {}
    comparacion.value.error = mensaje;
  } finally {
    if (comparacion.value) comparacion.value.cargando = false;
  }
}
function cerrarComparacion() {
  if (comparacion.value?.propuesto) URL.revokeObjectURL(comparacion.value.propuesto);
  comparacion.value = null;
}
onBeforeUnmount(cerrarComparacion);

// ── 4. Confirmar ──────────────────────────────────────────────────────────────
const motivo = ref("");
const confirmo = ref(false);
const confirmoIdentidad = ref(false);
const resultado = ref(null);
const motivoValido = computed(() => motivo.value.trim().length >= props.limites.motivo_min && motivo.value.trim().length <= props.limites.motivo_max);
const listoParaConfirmar = computed(() => plan.value && !plan.value.bloqueo && aCorregir.value.length > 0 && vistaPreviaVista.value && motivoValido.value && confirmo.value && (!tocaIdentidad.value || confirmoIdentidad.value));

async function confirmar() {
  if (!listoParaConfirmar.value) return;
  const r = await ejecutar("aplicar", route("credential-flow.lotes.correcciones.aplicar", props.lote.id), {
    ...cuerpoBase(), huella: plan.value.huella, operacion: operacion.value, motivo: motivo.value.trim(), confirmo: confirmo.value, confirmo_identidad: confirmoIdentidad.value,
  });
  if (!r) return;
  resultado.value = r;
  cerrarComparacion();
}
const ESTADO_RESULTADO = {
  COMPLETO: { titulo: "Corrección completa", clase: "bg-emerald-50 border-emerald-200 text-emerald-900" },
  PARCIAL: { titulo: "Corrección parcial", clase: "bg-amber-50 border-amber-200 text-amber-900" },
  SIN_CAMBIOS: { titulo: "No se reemplazó ningún certificado", clase: "bg-rose-50 border-rose-200 text-rose-900" },
  YA_APLICADA: { titulo: "Esta corrección ya se había aplicado", clase: "bg-slate-50 border-slate-200 text-slate-800" },
};
const GRUPOS = { oficiales: "Oficiales", qa: "Pruebas internas (QA)" };
const ESTADO_GRUPO = { hecho: "Reemplazados", fallo: "Falló: sus certificados siguen intactos", no_intentado: "No se intentó" };

function reiniciar() {
  resultado.value = null;
  plan.value = null;
  motivo.value = "";
  confirmo.value = false;
  confirmoIdentidad.value = false;
  // La página se recarga para ver las versiones nuevas como vigentes.
  window.location.reload();
}

const descargarNueva = (n) => descargar(`e${n.id}`, route("credential-flow.emisiones.descargar", n.id), `certificado-corregido-${n.id}-v${n.version}.pdf`);
const descargarZip = () => descargar("zip", route("credential-flow.lotes.correcciones.zip", [props.lote.id, resultado.value.operacion]), `certificados-corregidos-lote-${props.lote.id}.zip`);

// ── Historial de un certificado ───────────────────────────────────────────────
const historial = ref(null); // { nombre, versiones, cargando, error }
async function verHistorial(c) {
  historial.value = { nombre: c.nombre, versiones: [], cargando: true, error: null };
  try {
    const { data } = await axios.get(route("credential-flow.emisiones.versiones", c.id));
    historial.value.versiones = data.versiones;
  } catch {
    historial.value.error = "No se pudo cargar el historial.";
  } finally {
    historial.value.cargando = false;
  }
}

const formatFecha = (iso) => {
  if (!iso) return "—";
  const d = new Date(iso);
  return isNaN(d.getTime()) ? "—" : new Intl.DateTimeFormat("es-CO", { day: "numeric", month: "short", year: "numeric", hour: "numeric", minute: "2-digit", timeZone: "America/Bogota" }).format(d);
};
</script>

<template>
  <Head :title="`Corregir certificados · ${lote.nombre}`" />
  <AuthenticatedLayout>
    <Sidebar>
      <DashboardHeader title="Corregir certificados" :subtitle="lote.nombre">
        <template #actions>
          <div class="flex flex-wrap items-center gap-3 min-w-0">
            <Link :href="route('credential-flow.correcciones.index')" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-2xl bg-white border border-slate-200 text-sm font-bold text-slate-600 hover:bg-slate-50"><Search class="w-4 h-4" /> Buscar otro certificado</Link>
            <Link :href="route('credential-flow.lotes.show', lote.id)" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-2xl bg-white border border-slate-200 text-sm font-bold text-slate-600 hover:bg-slate-50"><ArrowLeft class="w-4 h-4" /> Volver a la base</Link>
          </div>
        </template>
      </DashboardHeader>

      <p class="mt-6 text-[13px] font-semibold text-slate-500 max-w-3xl">
        Corrige el certificado de una persona (o de varias seleccionadas) sin cambiar la base ni el evento. Cada certificado corregido sale como una versión nueva con un código nuevo; el anterior queda en el historial como reemplazado. No se envía ningún correo.
        <span v-if="!permisos.masiva" class="block mt-1">Puedes corregir un certificado a la vez. Corregir varios a la vez o cambiar el documento es solo para un super-administrador.</span>
      </p>

      <!-- Resultado -->
      <section v-if="resultado" class="mt-6 rounded-[2rem] border p-6 space-y-4" :class="ESTADO_RESULTADO[resultado.estado]?.clase" data-resultado :data-estado="resultado.estado">
        <div class="flex items-start gap-3">
          <CircleCheck v-if="resultado.estado === 'COMPLETO' || resultado.estado === 'YA_APLICADA'" class="w-6 h-6 shrink-0" />
          <CircleAlert v-else class="w-6 h-6 shrink-0" />
          <div class="min-w-0">
            <p class="text-lg font-extrabold">{{ ESTADO_RESULTADO[resultado.estado]?.titulo }}</p>
            <ul class="mt-1 space-y-0.5 text-[13px] font-semibold">
              <li v-for="(g, clave) in resultado.grupos" :key="clave">{{ GRUPOS[clave] }}: {{ ESTADO_GRUPO[g.estado] ?? g.estado }} {{ Object.keys(g.reemplazos ?? {}).length }} de {{ g.total }}<span v-if="g.error"> — {{ g.error.message }}</span></li>
            </ul>
            <p class="mt-2 text-[12px] font-semibold opacity-80">No se envió ningún correo. Enviar los certificados corregidos es una decisión aparte.</p>
            <p v-if="resultado.estado === 'PARCIAL'" class="mt-1 text-[12px] font-semibold">Para terminar, vuelve a revisar los mismos certificados: lo ya corregido aparecerá «Sin cambios» y solo se procesará lo pendiente.</p>
          </div>
        </div>
        <div v-if="resultado.nuevas.length" class="space-y-2">
          <div class="flex flex-wrap gap-2">
            <button v-for="n in resultado.nuevas.filter((x) => x.vigente)" :key="n.id" type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-white border border-slate-200 text-[12px] font-bold text-slate-700 hover:bg-slate-50 disabled:opacity-50" :disabled="generando !== null" data-accion="descargar-corregido" @click="descargarNueva(n)">
              <Loader2 v-if="generando === `e${n.id}`" class="w-3.5 h-3.5 animate-spin" /><FileDown v-else class="w-3.5 h-3.5" />
              Descargar certificado corregido<span v-if="resultado.nuevas.length > 1">: {{ n.nombre }}</span> (v{{ n.version }})
            </button>
          </div>
          <button v-if="resultado.nuevas.length > 1" type="button" class="inline-flex items-center gap-2 px-4 py-2.5 rounded-2xl bg-primary-vinotinto text-white text-sm font-bold disabled:opacity-50" :disabled="generando !== null" data-accion="descargar-zip-correccion" @click="descargarZip">
            <Loader2 v-if="generando === 'zip'" class="w-4 h-4 animate-spin" /><Archive v-else class="w-4 h-4" /> Descargar los corregidos (ZIP)
          </button>
          <p v-if="errorDescarga" class="text-[12px] font-bold text-rose-700">{{ errorDescarga.message }}</p>
        </div>
        <button type="button" class="inline-flex items-center gap-2 px-4 py-2 rounded-2xl bg-white border border-slate-200 text-sm font-bold text-slate-700" @click="reiniciar"><RotateCcw class="w-4 h-4" /> Hacer otra corrección</button>
      </section>

      <template v-else>
        <!-- 1. Certificados -->
        <section class="mt-6 bg-white rounded-[2rem] border border-slate-100 shadow-sm p-5 sm:p-6 space-y-4" data-paso="seleccion">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-base font-extrabold text-slate-900">1. Elige {{ permisos.masiva ? "los certificados" : "el certificado" }}</h2>
            <p class="text-[12px] font-bold text-slate-500" data-seleccionados>{{ seleccionados.length }} seleccionado(s) de {{ certificados.length }} vigentes</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <button v-for="f in FILTROS" :key="f.clave" type="button" class="px-3 py-1 rounded-full border text-[12px] font-bold" :class="filtro === f.clave ? 'bg-primary-vinotinto text-white border-primary-vinotinto' : 'bg-white text-slate-600 border-slate-200'" :data-filtro="f.clave" @click="filtro = f.clave">{{ f.rotulo }}</button>
            <input v-model="texto" type="search" placeholder="Buscar por nombre, documento o código" class="min-w-0 flex-1 basis-56 rounded-xl border border-slate-200 text-sm px-3 py-1.5" data-campo="buscar" />
          </div>
          <div v-if="permisos.masiva" class="flex flex-wrap items-center gap-3 text-[12px] font-bold">
            <button type="button" class="text-primary-vinotinto hover:underline" data-accion="seleccionar-visibles" @click="seleccionarVisibles">Seleccionar los {{ visibles.length }} que se ven</button>
            <button type="button" class="text-slate-500 hover:underline" @click="limpiarSeleccion">Quitar la selección</button>
            <label v-if="certificados.some((c) => c.qa)" class="inline-flex items-center gap-1.5 text-violet-700"><input v-model="incluirQa" type="checkbox" class="rounded" data-campo="incluir-qa" /> <FlaskConical class="w-3.5 h-3.5" /> Incluir las pruebas internas (QA) seleccionadas</label>
          </div>
          <div class="max-h-[26rem] overflow-y-auto overflow-x-auto rounded-2xl border border-slate-100">
            <table class="w-full text-sm">
              <thead class="bg-slate-50 text-[11px] font-black uppercase tracking-widest text-slate-400 sticky top-0">
                <tr><th class="p-3 w-10"></th><th class="p-3 text-left">Persona</th><th class="p-3 text-left">Certificado</th><th class="p-3"></th></tr>
              </thead>
              <tbody>
                <tr v-for="c in visibles" :key="c.id" class="border-t border-slate-100 hover:bg-slate-50/60" :data-certificado="c.id">
                  <td class="p-3"><input type="checkbox" class="rounded" :checked="seleccion.has(c.id)" :aria-label="`Seleccionar el certificado de ${c.nombre}`" @change="alternar(c)" /></td>
                  <td class="p-3 min-w-[12rem]">
                    <p class="font-bold text-slate-800 break-words">{{ c.nombre }}</p>
                    <p class="text-[12px] font-semibold text-slate-500">{{ c.documento }}</p>
                    <div class="mt-1 flex flex-wrap gap-1">
                      <span v-if="c.qa" class="px-2 py-0.5 rounded-full bg-violet-50 text-violet-700 text-[11px] font-bold">QA</span>
                      <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 text-[11px] font-bold">{{ c.virtual ? "Virtual" : "Presencial" }}</span>
                      <span v-for="(v, k) in c.propios" :key="k" class="px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 text-[11px] font-bold" :title="v">{{ campos.find((x) => x.campo === k)?.etiqueta ?? k }} propia</span>
                    </div>
                  </td>
                  <td class="p-3 whitespace-nowrap text-[12px] font-semibold text-slate-600">v{{ c.version }} · <span class="font-mono">{{ c.codigo }}</span><br />{{ formatFecha(c.emitido_at) }}</td>
                  <td class="p-3 text-right"><button type="button" class="inline-flex items-center gap-1 text-[12px] font-bold text-slate-600 hover:text-primary-vinotinto" data-accion="historial" @click="verHistorial(c)"><History class="w-3.5 h-3.5" /> Historial</button></td>
                </tr>
                <tr v-if="!visibles.length"><td colspan="4" class="p-6 text-center text-[13px] font-semibold text-slate-400">No hay certificados vigentes con ese filtro.</td></tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- 2. Qué corregir -->
        <section class="mt-6 bg-white rounded-[2rem] border border-slate-100 shadow-sm p-5 sm:p-6 space-y-4" data-paso="campos">
          <h2 class="text-base font-extrabold text-slate-900">2. Elige qué corregir</h2>
          <p class="text-[12px] font-semibold text-slate-500">Solo cambia el certificado de {{ seleccionados.length > 1 ? "las personas seleccionadas" : "esta persona" }}. Si el dato está mal para todo el evento, corrígelo con «Editar base».</p>
          <div class="grid gap-3 md:grid-cols-2">
            <div v-for="c in campos" :key="c.campo" class="rounded-2xl border p-4 space-y-2" :class="cambios[c.campo].activo ? 'border-primary-vinotinto/40 bg-primary-vinotinto/[0.03]' : 'border-slate-100'" :data-campo-correccion="c.campo">
              <label class="flex items-start gap-2 font-bold text-slate-800" :class="campoDeshabilitado(c) ? 'opacity-50' : ''">
                <input v-model="cambios[c.campo].activo" type="checkbox" class="mt-1 rounded" :disabled="!!campoDeshabilitado(c)" @change="activar(c)" />
                <span>{{ c.etiqueta }}<span v-if="c.identidad" class="ml-1 text-[11px] font-black text-amber-700">identidad</span></span>
              </label>
              <p v-if="campoDeshabilitado(c)" class="text-[12px] font-semibold text-slate-500">{{ campoDeshabilitado(c) }}</p>
              <p v-else-if="!c.impreso" class="text-[12px] font-semibold text-amber-700">La plantilla oficial de esta base no imprime este dato: corregirlo no cambiaría el PDF.</p>
              <template v-if="cambios[c.campo].activo && !campoDeshabilitado(c)">
                <p class="text-[12px] font-semibold text-slate-500">Actual: <span class="text-slate-700">{{ valorActual(c.campo) || "—" }}</span><span v-if="c.restaurable && comunes[c.campo]"> · De la base: <span class="text-slate-700">{{ comunes[c.campo] }}</span></span></p>
                <div v-if="c.restaurable" class="flex flex-wrap gap-3 text-[12px] font-bold text-slate-600">
                  <label class="inline-flex items-center gap-1"><input v-model="cambios[c.campo].modo" type="radio" value="valor" /> Escribir un valor</label>
                  <label class="inline-flex items-center gap-1"><input v-model="cambios[c.campo].modo" type="radio" value="restaurar" /> Volver al de la base</label>
                </div>
                <input v-if="cambios[c.campo].modo === 'valor'" v-model="cambios[c.campo].valor" type="text" class="w-full rounded-xl border border-slate-200 text-sm px-3 py-2" :aria-label="`Nuevo valor de ${c.etiqueta}`" :data-valor="c.campo" />
              </template>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-3">
            <button type="button" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-primary-vinotinto text-white text-sm font-bold disabled:opacity-40" :disabled="!puedeRevisar || enCurso !== null" data-accion="revisar" @click="revisar">
              <Loader2 v-if="enCurso === 'plan'" class="w-4 h-4 animate-spin" /> Revisar cambios
            </button>
            <p v-if="!seleccionados.length" class="text-[12px] font-semibold text-slate-500">Selecciona al menos un certificado.</p>
          </div>
          <p v-if="error && !plan" class="text-[13px] font-bold text-rose-700" role="alert" data-error>{{ error.message }}</p>
        </section>

        <!-- 3. Antes y después -->
        <section v-if="plan" class="mt-6 bg-white rounded-[2rem] border border-slate-100 shadow-sm p-5 sm:p-6 space-y-4" data-paso="plan">
          <h2 class="text-base font-extrabold text-slate-900">3. Revisa el antes y el después</h2>
          <div class="flex flex-wrap gap-2 text-[12px] font-bold" data-resumen-plan>
            <span class="px-3 py-1 rounded-full bg-primary-vinotinto/10 text-primary-vinotinto">Se reemplazan: {{ plan.resumen.a_corregir }}<span v-if="plan.resumen.qa"> ({{ plan.resumen.oficiales }} oficiales + {{ plan.resumen.qa }} QA)</span></span>
            <span class="px-3 py-1 rounded-full bg-slate-100 text-slate-600">Sin cambios: {{ plan.resumen.sin_cambios }}</span>
            <span class="px-3 py-1 rounded-full bg-slate-100 text-slate-600">Fuera: {{ plan.resumen.excluidos }}</span>
            <span v-if="plan.resumen.bloqueados" class="px-3 py-1 rounded-full bg-rose-50 text-rose-700">Bloqueados: {{ plan.resumen.bloqueados }}</span>
          </div>
          <div v-if="plan.bloqueo" class="rounded-2xl bg-rose-50 border border-rose-200 px-4 py-3 text-[13px] font-semibold text-rose-900" role="alert" data-bloqueo>
            <p class="font-extrabold">No se puede corregir así: {{ plan.bloqueo.message }}</p>
            <ul v-if="plan.bloqueo.detalles?.length" class="mt-1 list-disc pl-5">
              <li v-for="(d, i) in plan.bloqueo.detalles" :key="i">{{ d.nombre ? `${d.nombre}: ` : "" }}{{ d.mensaje ?? d.message }}</li>
            </ul>
          </div>
          <ul class="divide-y divide-slate-100 rounded-2xl border border-slate-100">
            <li v-for="item in plan.certificados" :key="item.emision_id" class="p-4 space-y-2" :data-plan-certificado="item.emision_id" :data-estado="item.estado">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-bold text-slate-800 min-w-0 break-words">{{ item.nombre ?? `Certificado #${item.emision_id}` }} <span v-if="item.version" class="text-[12px] font-semibold text-slate-400">v{{ item.version }}</span> <span v-if="item.grupo === 'qa'" class="px-2 py-0.5 rounded-full bg-violet-50 text-violet-700 text-[11px] font-bold">QA</span></p>
                <div class="flex items-center gap-2">
                  <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black" :class="ESTADOS[item.estado].clase">{{ ESTADOS[item.estado].rotulo }}</span>
                  <button v-if="item.estado === 'corregir'" type="button" class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-slate-900 text-white text-[12px] font-bold" data-accion="comparar" @click="comparar(item)"><Eye class="w-3.5 h-3.5" /> Ver PDF antes y después</button>
                </div>
              </div>
              <p v-if="item.motivo" class="text-[12px] font-semibold text-slate-500">{{ item.motivo }}</p>
              <dl v-if="item.cambios.length" class="grid gap-1 text-[13px]">
                <div v-for="d in item.cambios" :key="d.campo" class="grid sm:grid-cols-[10rem_1fr] gap-x-3">
                  <dt class="font-bold text-slate-500">{{ d.etiqueta }}</dt>
                  <dd class="min-w-0 break-words"><span class="line-through text-slate-400">{{ d.antes ?? "—" }}</span> → <span class="font-bold text-slate-900">{{ d.despues ?? "—" }}</span></dd>
                </div>
              </dl>
              <div v-if="item.estado === 'corregir' && item.otras_diferencias.length" class="rounded-xl bg-amber-50 px-3 py-2 text-[12px] font-semibold text-amber-900">
                Además cambiará, porque la base o la plantilla cambiaron después de emitir:
                <span v-for="d in item.otras_diferencias" :key="d.campo" class="block">{{ d.etiqueta }}: {{ d.antes ?? "—" }} → {{ d.despues ?? "—" }}</span>
              </div>
            </li>
          </ul>

          <!-- Comparación de PDF -->
          <div v-if="comparacion" class="rounded-2xl border border-slate-200 p-3 space-y-2" data-comparacion>
            <div class="flex items-center justify-between gap-2">
              <p class="text-[13px] font-extrabold text-slate-800 min-w-0 break-words">{{ comparacion.nombre }}</p>
              <button type="button" class="p-1.5 rounded-lg hover:bg-slate-100" aria-label="Cerrar la comparación" @click="cerrarComparacion"><X class="w-4 h-4" /></button>
            </div>
            <div class="grid gap-3 lg:grid-cols-2">
              <figure class="space-y-1"><figcaption class="text-[11px] font-black uppercase tracking-widest text-slate-400">Antes (vigente)</figcaption><iframe :src="comparacion.anterior" title="PDF vigente" class="w-full h-[28rem] rounded-xl border border-slate-100"></iframe></figure>
              <figure class="space-y-1">
                <figcaption class="text-[11px] font-black uppercase tracking-widest text-primary-vinotinto">Después (vista previa)</figcaption>
                <div v-if="comparacion.cargando" class="h-[28rem] grid place-items-center rounded-xl border border-slate-100"><Loader2 class="w-6 h-6 animate-spin text-slate-400" /></div>
                <p v-else-if="comparacion.error" class="h-[28rem] grid place-items-center rounded-xl border border-rose-100 bg-rose-50 p-4 text-center text-[13px] font-bold text-rose-700">{{ comparacion.error }}</p>
                <iframe v-else :src="comparacion.propuesto" title="PDF propuesto" class="w-full h-[28rem] rounded-xl border border-slate-100" data-pdf-propuesto></iframe>
              </figure>
            </div>
          </div>
        </section>

        <!-- 4. Confirmar -->
        <section v-if="plan && !plan.bloqueo && aCorregir.length" class="mt-6 bg-white rounded-[2rem] border border-slate-100 shadow-sm p-5 sm:p-6 space-y-3" data-paso="confirmar">
          <h2 class="text-base font-extrabold text-slate-900">4. Confirma</h2>
          <p v-if="!vistaPreviaVista" class="text-[12px] font-bold text-amber-700" data-falta-vista-previa>Antes de confirmar, abre «Ver PDF antes y después» de al menos un certificado.</p>
          <label class="block">
            <span class="text-[12px] font-bold text-slate-600">Motivo de la corrección (queda en el historial)</span>
            <textarea v-model="motivo" rows="2" :maxlength="limites.motivo_max" class="mt-1 w-full rounded-xl border border-slate-200 text-sm px-3 py-2" placeholder="Ejemplo: la participante pidió corregir la fecha del certificado" data-campo="motivo"></textarea>
            <span class="text-[11px] font-semibold text-slate-400">Entre {{ limites.motivo_min }} y {{ limites.motivo_max }} caracteres.</span>
          </label>
          <label class="flex items-start gap-2 text-[13px] font-semibold text-slate-700"><input v-model="confirmo" type="checkbox" class="mt-1 rounded" data-campo="confirmo" /> Entiendo que {{ aCorregir.length === 1 ? "el certificado anterior queda reemplazado" : "los certificados anteriores quedan reemplazados" }}: su código deja de ser válido y la versión nueva tendrá un código nuevo. No se envía ningún correo.</label>
          <label v-if="tocaIdentidad" class="flex items-start gap-2 text-[13px] font-semibold text-amber-800"><input v-model="confirmoIdentidad" type="checkbox" class="mt-1 rounded" data-campo="confirmo-identidad" /> Verifiqué la identidad de la persona con un soporte (documento o solicitud formal) antes de cambiar su nombre o documento.</label>
          <button type="button" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-2xl bg-primary-vinotinto text-white text-sm font-bold disabled:opacity-40" :disabled="!listoParaConfirmar || enCurso !== null" data-accion="confirmar" @click="confirmar">
            <Loader2 v-if="enCurso === 'aplicar'" class="w-4 h-4 animate-spin" />
            Reemplazar {{ aCorregir.length }} {{ aCorregir.length === 1 ? "certificado" : "certificados" }}
          </button>
          <p v-if="error" class="text-[13px] font-bold text-rose-700" role="alert" data-error>{{ error.message }}</p>
        </section>
      </template>
    </Sidebar>
  </AuthenticatedLayout>

  <!-- Historial de versiones -->
  <div v-if="historial" class="fixed inset-0 z-50 bg-slate-900/40 flex items-end sm:items-center justify-center p-0 sm:p-6" role="dialog" aria-modal="true" data-historial @click.self="historial = null">
    <div class="w-full sm:max-w-2xl max-h-[85vh] overflow-y-auto bg-white rounded-t-[2rem] sm:rounded-[2rem] p-6 space-y-4">
      <div class="flex items-start justify-between gap-3">
        <div class="min-w-0"><p class="text-[11px] font-black uppercase tracking-widest text-slate-400">Historial del certificado</p><p class="font-extrabold text-slate-900 break-words">{{ historial.nombre }}</p></div>
        <button type="button" class="p-1.5 rounded-lg hover:bg-slate-100" aria-label="Cerrar el historial" @click="historial = null"><X class="w-4 h-4" /></button>
      </div>
      <Loader2 v-if="historial.cargando" class="w-6 h-6 animate-spin text-slate-400" />
      <p v-else-if="historial.error" class="text-[13px] font-bold text-rose-700">{{ historial.error }}</p>
      <ol v-else class="space-y-3">
        <li v-for="v in historial.versiones" :key="v.id" class="rounded-2xl border border-slate-100 p-4 space-y-1 text-[13px]" :data-version="v.version">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-extrabold text-slate-800">Versión {{ v.version }} <span class="font-mono text-[12px] text-slate-500">{{ v.codigo }}</span></p>
            <span class="px-2.5 py-0.5 rounded-full text-[11px] font-black" :class="v.estado === 'emitida' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'">{{ v.estado === "emitida" ? "Vigente" : "Reemplazada o revocada" }}</span>
          </div>
          <p class="text-slate-500 font-semibold">Emitida {{ formatFecha(v.emitido_at) }}<span v-if="v.emitido_por"> por {{ v.emitido_por }}</span><span v-if="v.correccion"> · corrección del certificado</span></p>
          <ul v-if="v.cambios.length" class="text-slate-700">
            <li v-for="d in v.cambios" :key="d.campo"><span class="font-bold">{{ d.etiqueta }}:</span> <span class="line-through text-slate-400">{{ d.antes ?? "—" }}</span> → {{ d.despues ?? "—" }}</li>
          </ul>
          <p v-if="v.plantilla_cambio" class="text-slate-600 font-semibold">Cambió la plantilla.</p>
          <p v-if="v.revocado_at" class="text-slate-500 font-semibold">{{ v.motivo_revocacion }} ({{ formatFecha(v.revocado_at) }}<span v-if="v.revocado_por">, {{ v.revocado_por }}</span>)</p>
        </li>
      </ol>
    </div>
  </div>
</template>
