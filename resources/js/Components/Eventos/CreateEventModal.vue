<script setup>
import { ref, computed, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import {
  SquareSquare,
  MapPin,
  Save,
  Plus,
  Trash2,
  Columns,
  LayoutGrid,
  List,
  Calendar,
  X,
  Globe,
  Palette,
  Info,
} from "lucide-vue-next";
import BaseStepperModal from "../Modales/BaseStepperModal.vue";
import RevisionFechas from "./RevisionFechas.vue";
import FormInput from "../Shared/inputs/FormInput.vue";
import { moduloSinModalidad } from "@/Composables/Eventos/tarifasEvento.js";
import {
  PUBLICAMENTE_HABLANDO,
  SERIE_PUBLICAMENTE_HABLANDO,
  esSinCosto,
  finPropuesto,
} from "@/Composables/Eventos/publicamenteHablando.js";

const props = defineProps({
  show: { type: Boolean, default: false },
  estados: { type: Array, default: () => [] },
  areas: { type: Array, default: () => [] },
  formularios: { type: Array, default: () => [] },
  organizador: { type: Array, default: () => [] },
  conferencistas: { type: Array, default: () => [] },
  mode: { type: String, default: "create" },
  evento: { type: Object, default: null },
});

const emit = defineEmits(["close", "openDependency", "success"]);

// Fechas: en el paso de agenda no se avanza con errores ni con advertencias sin confirmar.
const PASO_AGENDA = 2;
const pasoActual = ref(1);
const fechasListas = ref(true);

// --- ESTADOS DE LA VISTA PREVIA ---
const deviceMode = ref("desktop");
const previewImageUrl = ref(null);
const previewMovilUrl = ref(null);

const missingDependencies = computed(() => {
  const missing = [];
  if (props.areas.length === 0)
    missing.push({
      id: "areas",
      name: "Áreas de Formación",
      route: "admin.areas.create",
    });
  // if (props.formularios.length === 0)
  //   missing.push({
  //     id: "formularios",
  //     name: "Formularios Base",
  //     route: "admin.formularios.create",
  //   });
  if (props.conferencistas.length === 0)
    missing.push({
      id: "conferencistas",
      name: "Perfil de Conferencistas",
      route: "admin.conferencistas.create",
    });
  return missing;
});

const form = useForm({
  id: null,
  id_origen_duplicado: null,
  linea_evento: "",
  titulo: "",
  modo_evento: null,
  subtitulo: "",
  area_formacion_id: "",
  estado_id: "",
  modalidad: null,
  fecha_hora_inicio: "",
  fecha_hora_fin: "",
  fecha_hora_inicio: "",
  fecha_hora_fin: "",
  confirmacion_fechas: "",
  ubicacion: null,
  formulario_base_id: "",
  conferencistas: [],
  color_hex_secundario: null,
  estilo_temario: "lista",
  estilo_expertos: "lista",
  estilo_plantilla: "clasico",
  estilo_card: "minimalista",
  texto_dinamico: "",
  tipo_evento: null,

  precio_jornada: 0,
  precio_seminario: 0,
  precio_seminario_presencial: 0,
  precio_jornada_presencial: 0,
  precio_jornada_virtual: 0,
  precio_jornada_streaming: 0,
  precio_seminario_streaming: 0,
  precio_modulo: 0,
  precio_modulo_virtual: 0,
  precio_cng: 0,
  precio_cng_virtual: 0,
  precio_curso_intensivo_hibrido: 0,
  precio_curso_intensivo_virtual: 0,
  precio_diplomado_hibrido: 0,
  precio_diplomado_virtual: 0,

  imagen_relacionada: null,
  imagen_movil: null,
  url_folleto: null,
  url_formulario_inscripcion: null,
  url_folleto_secundario: null,
  organizador_id: "",
  tiene_oferta_valor: false,
  oferta_valor: "N/A",
  representantes: [],

  contenido_tematico: [{ tema: "(Escribe algo...)", subtemas: [""] }],
});

const camposPrecioActivos = computed(() => {
  const mapa = {
    'SEMINARIO': ['precio_seminario'],
    'JORNADA': ['precio_jornada'],
    'MODULO': ['precio_modulo'],
    'MODULO_VIRTUAL': ['precio_modulo_virtual'],
    'CNG': ['precio_cng'],
    'CNG_VIRTUAL': ['precio_cng_virtual'],
    'CURSO_INTENSIVO_VIRTUAL': ['precio_curso_intensivo_virtual'],
    'CURSO_INTENSIVO_HIBRIDO': ['precio_curso_intensivo_hibrido'],
    'DIPLOMADO_VIRTUAL': ['precio_diplomado_virtual'],
    'DIPLOMADO_HIBRIDO': ['precio_diplomado_hibrido'],
    
    // Combos / Duplas (hasta 5 precios simultáneos si es necesario)
    'CI_CNG': ['precio_curso_intensivo_hibrido', 'precio_cng'],
    'JOR_MOD': ['precio_jornada', 'precio_modulo'],
    'CUR_CNG_MOD_DUPLA': [
      'precio_curso_intensivo_hibrido', 
      'precio_curso_intensivo_virtual', 
      'precio_cng',
      'precio_cng_virtual', 
      'precio_modulo_virtual'
    ],
    'CUR_DUPLA': ['precio_curso_intensivo_hibrido', 'precio_curso_intensivo_virtual'],
    'CNG_DUPLA': ['precio_cng', 'precio_cng_virtual'],
    'MOD_DUPLA': ['precio_modulo', 'precio_modulo_virtual'],
    'SEM_DUPLA': ['precio_seminario_presencial', 'precio_seminario_streaming'],
    'JOR_DUPLA': ['precio_jornada_presencial', 'precio_jornada_virtual'],

    // Jornada de actualización: cuatro formas de asistir, cada una con su importe. La virtual completa y
    // la de streaming pueden valer lo mismo y aun así son productos distintos (los módulos en días
    // sucesivos frente a la transmisión en vivo del día presencial), por eso tienen campos separados.
    'JOR_ACTUALIZACION': [
      'precio_modulo_virtual',
      'precio_jornada_virtual',
      'precio_jornada_streaming',
      'precio_jornada_presencial'
    ]
  };

  return mapa[form.tipo_evento] || [];
});

// Duplas con asistencia presencial y otra remota (streaming o virtual): modalidad Híbrido y sede presencial.
const DUPLAS_HIBRIDAS = ['SEM_DUPLA', 'JOR_DUPLA', 'JOR_ACTUALIZACION'];
const esDuplaHibrida = computed(() => DUPLAS_HIBRIDAS.includes(form.tipo_evento));

watch(
  () => form.tipo_evento,
  (tipo) => {
    if (DUPLAS_HIBRIDAS.includes(tipo)) form.modalidad = 'Híbrido';
  }
);

// Públicamente Hablando: gratuito, una hora propuesta y la serie como línea de formación. Al editar una
// edición guardada se conservan sus datos; solo se completa lo que esté vacío.
const esPublicamenteHablando = computed(() => form.tipo_evento === PUBLICAMENTE_HABLANDO);
const sinCosto = computed(() => esSinCosto(form.tipo_evento));

watch(
  () => form.tipo_evento,
  (tipo) => {
    if (esSinCosto(tipo)) {
      form.tiene_oferta_valor = false;
    }
    if (tipo !== PUBLICAMENTE_HABLANDO) return;

    if (!form.modo_evento) form.modo_evento = SERIE_PUBLICAMENTE_HABLANDO;
    if (!form.modalidad) form.modalidad = "Virtual";
    form.fecha_hora_fin = finPropuesto(form.fecha_hora_inicio, form.fecha_hora_fin);
    if (!form.contenido_tematico?.length) form.contenido_tematico = [{ tema: "", subtemas: [] }];
  }
);

watch(
  () => form.fecha_hora_inicio,
  (inicio, anterior) => {
    if (esPublicamenteHablando.value) {
      form.fecha_hora_fin = finPropuesto(inicio, form.fecha_hora_fin, anterior);
    }
  }
);
const selectedArea = computed(
  () =>
    props.areas.find((a) => a.id === form.area_formacion_id) || {
      nombre: "Área Académica",
      color_hex_principal: "#64748b",
    }
);

const formatPrice = (val) => {
  if (!val) return "Gratuito";
  return new Intl.NumberFormat("es-CO", {
    style: "currency",
    currency: "COP",
    maximumFractionDigits: 0,
  }).format(val);
};

const formatRangeFull = (range) => {
  if (!range || !range[0]) return "Fecha por definir";
  const start = new Date(range[0]);
  const end = range[1] ? new Date(range[1]) : null;
  const getDayName = (d) => d.toLocaleString("es-ES", { weekday: "long" });
  const getDayNum = (d) => d.getDate();
  const getMonth = (d) => d.toLocaleString("es-ES", { month: "long" });
  const getYear = (d) => d.getFullYear();

  if (!end || start.getTime() === end.getTime()) {
    return `${getDayName(start)} ${getDayNum(start)} de ${getMonth(start)} — todo el día`;
  }
  if (start.getMonth() === end.getMonth() && start.getFullYear() === end.getFullYear()) {
    return `${getDayName(start)} ${getDayNum(start)} y ${getDayName(end)} ${getDayNum(
      end
    )} de ${getMonth(start)} de ${getYear(start)}`;
  }
  return `${getDayName(start)} ${getDayNum(start)} de ${getMonth(start)} — ${getDayName(
    end
  )} ${getDayNum(end)} de ${getMonth(end)} de ${getYear(end)}`;
};

const addTema = () => {
  form.contenido_tematico.push({ tema: "", subtemas: [""] });
};
const removeTema = (i) => form.contenido_tematico.splice(i, 1);
const addSubtema = (ti) => form.contenido_tematico[ti].subtemas.push("");
const removeSubtema = (ti, si) => form.contenido_tematico[ti].subtemas.splice(si, 1);

// --- LÓGICA DEL BUSCADOR ---
const searchQuery = ref("");

// Filtramos la lista basándonos en el buscador
const conferencistasFiltrados = computed(() => {
  if (!searchQuery.value) return props.conferencistas;

  const query = searchQuery.value.toLowerCase();

  return props.conferencistas.filter((s) => {
    const fullName = `${s.primer_nombre} ${s.primer_apellido}`.toLowerCase();
    // Busca por nombre o por el área encargada
    return (
      fullName.includes(query) ||
      (s.areas_encargadas?.nombre &&
        s.areas_encargadas.nombre.toLowerCase().includes(query))
    );
  });
});

// Obtiene los objetos completos de los conferencistas seleccionados respetando el orden exacto de form.conferencistas
const conferencistasSeleccionados = computed(() => {
  return form.conferencistas
    .map((id) => props.conferencistas.find((s) => s.id === id))
    .filter(Boolean); // Filtra por si acaso hay algún null
});

const toggleSpeaker = (id) => {
  const index = form.conferencistas.indexOf(id);
  if (index === -1) {
    form.conferencistas.push(id);
  } else {
    form.conferencistas.splice(index, 1);
  }
};

const clearForm = () => {
  pasoActual.value = 1;
  fechasListas.value = true;
  form.confirmacion_fechas = "";
  form.id = null;
  form.id_origen_duplicado = null;
  form.modo_evento = "";
  form.titulo = "";
  form.subtitulo = "";
  form.area_formacion_id = "";
  form.estado_id = "";
  form.tipo_evento = "";
  form.modalidad = "";
  form.fecha_hora_inicio = "";
  form.fecha_hora_fin = "";
  form.ubicacion = "";

  form.precio_jornada = 0;
  form.precio_seminario = 0;
  form.precio_seminario_presencial = 0;
  form.precio_jornada_presencial = 0;
  form.precio_jornada_virtual = 0;
  form.precio_jornada_streaming = 0;
  form.precio_seminario_streaming = 0;
  form.precio_modulo = 0;
  form.precio_modulo_virtual = 0;
  form.precio_cng = 0;
  form.precio_cng_virtual = 0;
  form.precio_curso_intensivo_hibrido = 0;
  form.precio_curso_intensivo_virtual = 0;
  form.precio_diplomado_hibrido = 0;
  form.precio_diplomado_virtual = 0;

  form.tiene_oferta_valor = false;
  form.oferta_valor = "N/A";

  form.conferencistas = [];
  form.contenido_tematico = [{ tema: "", subtemas: [""] }];

  form.color_hex_secundario = "#4F46E5";
  form.estilo_temario = "lista";
  form.estilo_expertos = "lista";
  form.estilo_plantilla = "";
  form.estilo_card = "minimalista";
  form.texto_dinamico = "";

  form.imagen_relacionada = null;
  form.imagen_movil = null;
  form.url_folleto = null;
  form.url_folleto_secundario = null;
  form.url_formulario_inscripcion = "";
  form.organizador_id = "";

  form.clearErrors();
  previewImageUrl.value = null;
  previewMovilUrl.value = null;
};

watch(
  () => form.imagen_relacionada,
  (file) => {
    if (file instanceof File) previewImageUrl.value = URL.createObjectURL(file);
  }
);

watch(
  () => form.imagen_movil,
  (file) => {
    if (file instanceof File) previewMovilUrl.value = URL.createObjectURL(file);
  }
);

watch(
  () => [props.show, props.evento, props.mode],
  ([isVisible, evento, mode]) => {
    if (isVisible) {
      if ((mode === "edit" || mode === "duplicate") && evento) {
        form.id = mode === "edit" ? evento.id : null;
        form.id_origen_duplicado = mode === "duplicate" ? evento.id : null;

        form.modo_evento = evento.modo_evento || null;
        form.titulo = mode === "duplicate" ? `${evento.titulo} (Copia)` : evento.titulo;
        form.subtitulo = evento.subtitulo || null;
        form.area_formacion_id = evento.area_formacion_id || null;
        form.estado_id = mode === "duplicate" ? 1 : evento.estado_id || null;
        form.tipo_evento = evento.tipo_evento || null;
        form.modalidad = evento.modalidad || null;
        form.ubicacion = evento.ubicacion || null;

        form.precio_jornada = evento.precio_jornada || 0;
        form.precio_seminario = evento.precio_seminario || 0;
        form.precio_seminario_presencial = evento.precio_seminario_presencial || 0;
        form.precio_jornada_presencial = evento.precio_jornada_presencial || 0;
        form.precio_jornada_virtual = evento.precio_jornada_virtual || 0;
        form.precio_jornada_streaming = evento.precio_jornada_streaming || 0;
        form.precio_seminario_streaming = evento.precio_seminario_streaming || 0;
        form.precio_modulo = evento.precio_modulo || 0;
        form.precio_modulo_virtual = evento.precio_modulo_virtual || 0;
        form.precio_cng = evento.precio_cng || 0;
        form.precio_cng_virtual = evento.precio_cng_virtual || 0;
        form.precio_curso_intensivo_hibrido = evento.precio_curso_intensivo_hibrido || 0;
        form.precio_curso_intensivo_virtual = evento.precio_curso_intensivo_virtual || 0;
        form.precio_diplomado_hibrido = evento.precio_diplomado_hibrido || 0;
        form.precio_diplomado_virtual = evento.precio_diplomado_virtual || 0;

        form.tiene_oferta_valor = !!evento.oferta_valor;
        form.oferta_valor = evento.oferta_valor || null;

        form.texto_dinamico = evento.texto_dinamico || null;
        form.color_hex_secundario = evento.color_hex_secundario || "#4F46E5";
        form.estilo_temario = evento.estilo_temario || "lista";
        form.estilo_expertos = evento.estilo_expertos || "lista";
        form.estilo_plantilla = evento.estilo_plantilla || "lista";
        form.estilo_card = evento.estilo_card || "lista";

        form.url_formulario_inscripcion = evento.url_formulario_inscripcion || null;
        form.organizador_id = evento.organizador_id || null;

        form.imagen_relacionada = null;
        form.imagen_movil = null;
        form.url_folleto = null;
        form.url_folleto_secundario = null;
        form.conferencistas = evento.conferencistas
          ? evento.conferencistas.map((s) => s.id)
          : [];

        const formatForInput = (dbDate) => {
          if (!dbDate) return "";
          return dbDate.replace(" ", "T").substring(0, 16);
        };

        form.confirmacion_fechas = "";
        form.fecha_hora_inicio = formatForInput(evento.fecha_hora_inicio);
        form.fecha_hora_fin = formatForInput(evento.fecha_hora_fin);

        const rawModulos =
          evento.contenido_tematico?.modulos || evento.contenido_tematico;
        if (rawModulos) {
          form.contenido_tematico = JSON.parse(JSON.stringify(rawModulos)).map((m) => ({
            tema: m.tema || "",
            subtemas: m.subtemas || [],
          }));
        } else {
          form.contenido_tematico = [{ tema: "", subtemas: [""] }];
        }

        previewImageUrl.value = evento.imagen_relacionada
          ? evento.imagen_relacionada.startsWith("http")
            ? evento.imagen_relacionada
            : `/storage/${evento.imagen_relacionada}`
          : null;
        previewMovilUrl.value = evento.imagen_movil ? `/storage/${evento.imagen_movil}` : null;

        form.defaults();
      } else {
        clearForm();
      }
    } else {
      clearForm();
    }
  },
  { deep: true, immediate: true }
);

const submit = () => {
  const url = form.id ? route("eventos.update", form.id) : route("eventos.store");

  form
    .transform((data) => {
      const todosLosPrecios = [
        "precio_jornada",
        "precio_seminario",
        "precio_seminario_presencial",
        "precio_jornada_presencial",
        "precio_jornada_virtual",
        "precio_jornada_streaming",
        "precio_seminario_streaming",
        "precio_modulo",
        "precio_modulo_virtual",
        "precio_cng",
        "precio_cng_virtual",
        "precio_curso_intensivo_hibrido",
        "precio_curso_intensivo_virtual",
        "precio_diplomado_hibrido",
        "precio_diplomado_virtual",
      ];
      todosLosPrecios.forEach((campo) => {
        if (!camposPrecioActivos.value.includes(campo)) data[campo] = 0;
      });

      const ofertaFinal = data.tiene_oferta_valor ? data.oferta_valor : null;

      const temarioLimpio = (data.contenido_tematico || [])
        .filter((m) => m && m.tema && typeof m.tema === "string" && m.tema.trim() !== "")
        .map((m) => ({
          ...m,
          subtemas: (m.subtemas || []).filter(
            (s) => s && typeof s === "string" && s.trim() !== ""
          ),
        }));

      const formatToDB = (dateStr) =>
        dateStr ? dateStr.replace("T", " ") + ":00" : null;

      const start = formatToDB(data.fecha_hora_inicio);
      const end = formatToDB(data.fecha_hora_fin) || start;

      return {
        ...data,
        _method: form.id ? "put" : "post",
        fecha_hora_inicio: start,
        fecha_hora_fin: end,
        oferta_valor: ofertaFinal,
        contenido_tematico: temarioLimpio,
      };
    })
    .post(url, {
      forceFormData: true,
      onSuccess: () => {
        emit("success");
        emit("close");
        form.reset();
      },
    });
};

const toggleSubtemas = (modulo) => {
  if (modulo.subtemas.length > 0) {
    modulo.subtemas = [];
  } else {
    modulo.subtemas.push("");
  }
};
</script>

<template>
  <BaseStepperModal
    :show="show"
    :title="
      mode === 'edit'
        ? 'Editar Publicación'
        : mode === 'duplicate'
        ? 'Duplicar Evento'
        : 'Nueva Publicación'
    "
    :totalSteps="4"
    :icon="mode === 'edit' ? Save : Globe"
    :activeColor="selectedArea.color_hex_principal"
    :loading="form.processing"
    :errors="form.errors"
    :isValid="pasoActual !== PASO_AGENDA || fechasListas"
    @step-change="pasoActual = $event"
    @close="emit('close')"
    @submit="submit"
  >
    <template #default="{ currentStep }">
      <div class="flex flex-col lg:flex-row gap-8 h-full">
        <div class="w-full space-y-6">
          <div class="bg-white p-6 rounded-[2rem] border border-slate-100 shadow-sm">
            <div v-if="currentStep === 1" class="space-y-5 animate-in">
              <h4 class="text-[14px] font-medium text-slate-400 flex items-center gap-2">
                <Info class="w-3 h-3" /> Identidad del Evento
              </h4>

              <div class="flex flex-col sm:flex-row justify-between gap-4">
                <FormInput
                  label="Línea de formación"
                  v-model="form.modo_evento"
                  placeholder="Ej: Seminario de actualización"
                  type="text"
                  icon="subtitles"
                  :activeColor="selectedArea.color_hex_principal"
                  :max="100"
                  :error="form.errors.modo_evento"
                  required
                />
                <FormInput
                  label="Área Académica"
                  type="select"
                  v-model="form.area_formacion_id"
                  :error="form.errors.area_formacion_id"
                  :options="areas"
                  icon="category"
                  :activeColor="selectedArea.color_hex_principal"
                  required
                />
              </div>

              <FormInput
                label="Título Principal"
                v-model="form.titulo"
                placeholder="Ej: Gestión Financiera Pública"
                type="text"
                icon="title"
                :activeColor="selectedArea.color_hex_principal"
                :max="150"
                :error="form.errors.titulo"
                required
              />
              <FormInput
                label="Subtítulo descriptivo"
                v-model="form.subtitulo"
                placeholder="Un eslogan llamativo o complemento del título"
                type="text"
                icon="subtitles"
                :activeColor="selectedArea.color_hex_principal"
                :max="200"
                :error="form.errors.subtitulo"
              />
            </div>

            <div v-if="currentStep === 2" class="space-y-5 animate-in">
              <h4
                class="text-[10px] font-black uppercase text-slate-400 tracking-widest flex items-center gap-2"
              >
                <Calendar class="w-3 h-3" /> Agenda y Costos
              </h4>

              <div class="flex flex-col sm:flex-row justify-between gap-4">
                <FormInput
                  label="Inicio de Jornada"
                  type="datetime-local"
                  v-model="form.fecha_hora_inicio"
                  :error="form.errors.fecha_hora_inicio"
                  icon="calendar_clock"
                  :activeColor="selectedArea.color_hex_principal"
                  required
                />
                <FormInput
                  label="Fin de Jornada"
                  type="datetime-local"
                  v-model="form.fecha_hora_fin"
                  :error="form.errors.fecha_hora_fin"
                  icon="event_busy"
                  :activeColor="selectedArea.color_hex_principal"
                  required
                />
              </div>

              <RevisionFechas
                v-model="form.confirmacion_fechas"
                :eventoId="form.id"
                :inicio="form.fecha_hora_inicio || ''"
                :fin="form.fecha_hora_fin || ''"
                @estado="fechasListas = $event"
              />

              <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <FormInput
                  label="Modalidad"
                  type="select"
                  v-model="form.modalidad"
                  :error="form.errors.modalidad"
                  :options="esDuplaHibrida ? ['Híbrido'] : ['Presencial', 'Virtual', 'Híbrida', 'Híbrido']"
                  :activeColor="selectedArea.color_hex_principal"
                  icon="sensors"
                  required
                />
                <FormInput
                  v-if="form.modalidad === 'Presencial' || esDuplaHibrida"
                  :label="esDuplaHibrida ? 'Sede presencial' : 'Ubicación / Link'"
                  v-model="form.ubicacion"
                  :error="form.errors.ubicacion"
                  icon="map"
                  :activeColor="selectedArea.color_hex_principal"
                  placeholder="Lugar del evento"
                  required
                />
              </div>
             <div class="space-y-6">
  <!-- Selector Principal -->
  <FormInput
    label="Tipo de Evento"
    type="select"
    v-model="form.tipo_evento"
    :options="[
      'SEMINARIO', 'JORNADA', { value: 'MODULO', label: 'MODULO · Módulo' }, 'MODULO_VIRTUAL', 'CNG', 'CNG_VIRTUAL',
      'CURSO_INTENSIVO_VIRTUAL', 'CURSO_INTENSIVO_HIBRIDO', 'DIPLOMADO_VIRTUAL',
      'DIPLOMADO_HIBRIDO', 'CI_CNG', 'JOR_MOD', 'CUR_CNG_MOD_DUPLA', 'CUR_DUPLA',
      'CNG_DUPLA', 'MOD_DUPLA', 'SEM_DUPLA',
      { value: 'JOR_DUPLA', label: 'JOR_DUPLA · Jornada presencial y virtual' },
      { value: 'JOR_ACTUALIZACION', label: 'JOR_ACTUALIZACION · Jornada de actualización (módulos, virtual, streaming y presencial)' },
      { value: 'PUB_HABLANDO', label: 'PUB_HABLANDO · Públicamente Hablando (sin costo)' }
    ]"
    icon="category"
    :activeColor="selectedArea?.color_hex_principal"
    :error="form.errors.tipo_evento"
    required
  />

  <!-- Grid Dinámico de Precios -->
  <div v-if="camposPrecioActivos.length > 0" class="p-5 border border-slate-200 rounded-2xl bg-slate-50/50 space-y-4">
    <h4 class="text-sm font-bold text-slate-700 flex items-center gap-2">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
      </svg>
      Configuración de Tarifas
    </h4>
    
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 items-end">
      
      <FormInput
        v-if="camposPrecioActivos.includes('precio_jornada')"
        label="Precio Jornada" type="number" v-model="form.precio_jornada"
        icon="payments" :error="form.errors.precio_jornada" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_jornada_presencial')"
        label="Precio jornada (presencial)" type="number" v-model="form.precio_jornada_presencial"
        icon="payments" :error="form.errors.precio_jornada_presencial" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_jornada_virtual')"
        label="Precio jornada (virtual)" type="number" v-model="form.precio_jornada_virtual"
        icon="payments" :error="form.errors.precio_jornada_virtual" required
      />

      <!-- La transmisión en vivo de la jornada presencial. No lleva «required»: un evento puede
           no venderla, y entonces se deja en 0 y la página pública no la publica. -->
      <FormInput
        v-if="camposPrecioActivos.includes('precio_jornada_streaming')"
        label="Precio jornada (streaming)" type="number" v-model="form.precio_jornada_streaming"
        icon="payments" :error="form.errors.precio_jornada_streaming"
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_seminario')"
        label="Precio Seminario" type="number" v-model="form.precio_seminario"
        icon="payments" :error="form.errors.precio_seminario" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_seminario_presencial')"
        label="Precio seminario (presencial)" type="number" v-model="form.precio_seminario_presencial"
        icon="payments" :error="form.errors.precio_seminario_presencial" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_seminario_streaming')"
        label="Precio seminario (streaming)" type="number" v-model="form.precio_seminario_streaming"
        icon="payments" :error="form.errors.precio_seminario_streaming" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_modulo')"
        :label="moduloSinModalidad(form.tipo_evento, form.modalidad) ? 'Precio módulo' : 'Precio Módulo (Presencial)'"
        type="number" v-model="form.precio_modulo"
        icon="payments" :error="form.errors.precio_modulo" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_modulo_virtual')"
        label="Precio Módulo (Virtual)" type="number" v-model="form.precio_modulo_virtual"
        icon="payments" :error="form.errors.precio_modulo_virtual" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_cng')"
        label="Precio Congreso (Presencial)" type="number" v-model="form.precio_cng"
        icon="payments" :error="form.errors.precio_cng" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_cng_virtual')"
        label="Precio Congreso (Virtual)" type="number" v-model="form.precio_cng_virtual"
        icon="payments" :error="form.errors.precio_cng_virtual" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_curso_intensivo_hibrido')"
        label="Curso Intensivo (Híbrido)" type="number" v-model="form.precio_curso_intensivo_hibrido"
        icon="payments" :error="form.errors.precio_curso_intensivo_hibrido" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_curso_intensivo_virtual')"
        label="Curso Intensivo (Virtual)" type="number" v-model="form.precio_curso_intensivo_virtual"
        icon="payments" :error="form.errors.precio_curso_intensivo_virtual" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_diplomado_hibrido')"
        label="Diplomado (Híbrido)" type="number" v-model="form.precio_diplomado_hibrido"
        icon="payments" :error="form.errors.precio_diplomado_hibrido" required
      />

      <FormInput
        v-if="camposPrecioActivos.includes('precio_diplomado_virtual')"
        label="Diplomado (Virtual)" type="number" v-model="form.precio_diplomado_virtual"
        icon="payments" :error="form.errors.precio_diplomado_virtual" required
      />

    </div>
  </div>

  <div
    v-if="sinCosto"
    class="p-4 border border-emerald-200 rounded-2xl bg-emerald-50/60 text-[12px] text-emerald-800 leading-relaxed"
    data-sin-costo
  >
    <p class="font-bold">Evento sin costo, previa inscripción.</p>
    <p>
      Se guarda sin tarifas ni paquetes y no exige sede ni folleto. Se propone una hora de duración: puedes
      cambiar el inicio y el fin.
    </p>
  </div>
</div>
            </div>

            <div v-if="currentStep === 3" class="space-y-6 animate-in">
              <p
                v-if="form.errors.contenido_tematico"
                class="text-[11px] font-bold text-red-500 mb-2"
              >
                {{ form.errors.contenido_tematico }}
              </p>
              <div v-if="esPublicamenteHablando" class="space-y-2" data-descripcion-edicion>
                <h4 class="text-[10px] font-black uppercase text-slate-400 tracking-widest">
                  Descripción de la edición
                </h4>
                <textarea
                  v-model="form.contenido_tematico[0].tema"
                  rows="5"
                  maxlength="1000"
                  placeholder="¿De qué trata esta edición? Se muestra en la ficha pública."
                  class="w-full text-sm border-slate-200 rounded-2xl p-4 text-slate-700 focus:ring-1 focus:ring-slate-300"
                ></textarea>
                <p
                  v-if="form.errors['contenido_tematico.0.tema']"
                  class="text-[10px] font-bold text-red-500"
                >
                  {{ form.errors["contenido_tematico.0.tema"] }}
                </p>
              </div>

              <div v-if="!esPublicamenteHablando" class="flex justify-between items-center">
                <h4
                  class="text-[10px] font-black uppercase text-slate-400 tracking-widest"
                >
                  Temario Académico
                </h4>

                <button
                  @click="addTema"
                  class="text-xs font-bold flex items-center gap-1 hover:bg-rose-50 px-2 py-1 rounded-lg transition-all"
                  :style="{
                    color: selectedArea.color_hex_principal || '#f97316',
                  }"
                >
                  <Plus class="w-3 h-3" /> Nuevo Módulo
                </button>
              </div>

              <div
                v-if="!esPublicamenteHablando"
                class="max-h-[450px] overflow-y-auto pr-2 custom-scroll space-y-4 py-2"
              >
                <div
                  v-for="(modulo, ti) in form.contenido_tematico"
                  :key="ti"
                  class="bg-white p-5 rounded-2xl border border-slate-200 shadow-sm transition-all"
                >
                  <div class="flex items-center gap-3 mb-4">
                    <div
                      class="w-8 h-8 rounded-full flex items-center justify-center text-[10px] font-black text-white"
                      :style="{ backgroundColor: selectedArea.color_hex_principal }"
                    >
                      {{ ti + 1 }}
                    </div>
                    <input
                      v-model="modulo.tema"
                      placeholder="Nombre del módulo..."
                      class="flex-1 border-none p-0 text-sm font-black text-slate-800 placeholder:text-slate-300 focus:ring-0"
                    />
                    <button
                      @click="removeTema(ti)"
                      class="text-slate-300 hover:text-red-500 transition-colors"
                    >
                      <Trash2 class="w-4 h-4" />
                    </button>
                  </div>
                  <p
                    v-if="form.errors[`contenido_tematico.${ti}.tema`]"
                    class="text-[10px] font-bold text-red-500 ml-11 mb-3"
                  >
                    {{ form.errors[`contenido_tematico.${ti}.tema`] }}
                  </p>

                  <div class="pl-11">
                    <button
                      type="button"
                      @click="toggleSubtemas(modulo)"
                      class="text-[10px] font-bold uppercase tracking-widest flex items-center gap-2 transition-colors"
                      :class="
                        modulo.subtemas?.length > 0
                          ? 'text-rose-600'
                          : 'text-slate-400 hover:text-slate-600'
                      "
                    >
                      <Plus class="w-3 h-3" />
                      {{
                        modulo.subtemas?.length > 0
                          ? "Ocultar subtemas"
                          : "Agregar subtemas"
                      }}
                    </button>

                    <div
                      v-if="modulo.subtemas?.length > 0"
                      class="mt-3 space-y-2 animate-in fade-in slide-in-from-top-2"
                    >
                      <div
                        v-for="(sub, si) in modulo.subtemas"
                        :key="si"
                        class="flex items-center gap-2 group"
                      >
                        <div
                          class="w-1.5 h-1.5 rounded-full"
                          :style="{ backgroundColor: selectedArea.color_hex_principal }"
                        ></div>
                        <input
                          v-model="modulo.subtemas[si]"
                          placeholder="Escribe un subtema..."
                          class="flex-1 bg-slate-50 border-none text-[12px] p-2 rounded-lg text-slate-600 focus:ring-1 focus:ring-slate-200"
                        />
                        <button
                          @click="removeSubtema(ti, si)"
                          class="text-slate-300 hover:text-red-500 opacity-0 group-hover:opacity-100 transition-opacity"
                        >
                          <X class="w-3 h-3" />
                        </button>
                      </div>

                      <button
                        type="button"
                        @click="addSubtema(ti)"
                        class="text-[10px] font-bold text-slate-400 hover:text-rose-600 flex items-center gap-1 mt-2 pl-4"
                      >
                        <Plus class="w-3 h-3" /> Añadir otro punto
                      </button>
                    </div>
                  </div>
                </div>
              </div>

              <div
                v-if="conferencistasSeleccionados.length > 0"
                class="mb-4 bg-slate-50 p-3 rounded-2xl border border-slate-100"
              >
                <h5
                  class="text-[9px] font-black uppercase text-slate-500 tracking-wider mb-2"
                >
                  Orden de aparición (Haz clic para remover)
                </h5>
                <div class="flex flex-wrap gap-2">
                  <div
                    v-for="(s, index) in conferencistasSeleccionados"
                    :key="s.id"
                    @click="toggleSpeaker(s.id)"
                    class="flex items-center gap-1.5 bg-white border border-rose-200 px-2.5 py-1 rounded-xl cursor-pointer hover:bg-rose-50 transition-colors"
                  >
                    <span
                      class="text-[10px] font-black text-rose-600 bg-rose-50 w-4 h-4 rounded-full flex items-center justify-center"
                    >
                      {{ index + 1 }}
                    </span>
                    <span class="text-[11px] font-bold text-slate-700">
                      {{ s.primer_nombre }} {{ s.primer_apellido }}
                    </span>
                    <X class="w-3 h-3 text-slate-400 hover:text-rose-600 ml-1" />
                  </div>
                </div>
              </div>
              <div>
                <h4
                  class="text-[10px] font-black uppercase text-slate-400 tracking-widest pt-2"
                >
                  {{ esPublicamenteHablando ? "Invitados" : "Expertos Asignados" }}
                </h4>

                <div class="my-3">
                  <input
                    v-model="searchQuery"
                    type="text"
                    placeholder="Buscar experto por nombre o área..."
                    class="w-full text-sm border-slate-200 rounded-xl focus:ring-rose-500 focus:border-rose-500 p-2.5"
                  />
                </div>

                <p
                  v-if="form.errors.conferencistas"
                  class="text-[11px] font-bold text-red-500 mb-2"
                >
                  {{ form.errors.conferencistas }}
                </p>

                <div class="grid grid-cols-2 gap-2 max-h-60 overflow-y-auto p-1">
                  <div
                    v-for="s in conferencistasFiltrados"
                    :key="s.id"
                    @click="toggleSpeaker(s.id)"
                    :class="
                      form.conferencistas.includes(s.id)
                        ? 'border-rose-600 bg-rose-50 shadow-sm'
                        : 'border-slate-100 bg-white hover:border-rose-200'
                    "
                    class="flex items-center gap-3 p-2 rounded-xl border-2 cursor-pointer transition-all"
                  >
                    <img
                      :src="
                        s.foto
                          ? '/storage/' + s.foto
                          : 'https://ui-avatars.com/api/?name=' +
                            s.primer_nombre +
                            '+' +
                            s.primer_apellido
                      "
                      class="w-8 h-8 rounded-full object-cover"
                    />
                    <span class="text-[12px] font-bold text-slate-700">
                      {{ s.primer_nombre }} {{ s.primer_apellido }}
                      <br />
                      <p
                        class="text-[11px] text-slate-700 truncate"
                        :style="{ color: selectedArea?.color_hex_principal || '#64748b' }"
                      >
                        {{ s.areas_encargadas?.nombre || "Sin área" }}
                      </p>
                    </span>
                  </div>

                  <div
                    v-if="conferencistasFiltrados.length === 0"
                    class="col-span-2 text-center text-xs text-slate-500 py-4"
                  >
                    No se encontraron expertos con ese nombre.
                  </div>
                </div>
              </div>

              <h4
                v-if="!sinCosto"
                class="text-[10px] font-black uppercase text-slate-400 tracking-widest pt-2"
              >
                Oferta de valor
              </h4>

              <div v-if="!sinCosto" class="bg-slate-50 p-6 rounded-3xl border border-slate-100 space-y-4">
                <div class="flex items-center justify-between">
                  <div>
                    <h4
                      class="text-[11px] font-black text-slate-800 uppercase tracking-widest"
                    >
                      ¿Tiene oferta de valor?
                    </h4>
                    <p class="text-[10px] text-slate-400 font-medium">
                      Activa para destacar un beneficio especial.
                    </p>
                  </div>

                  <button
                    type="button"
                    @click="form.tiene_oferta_valor = !form.tiene_oferta_valor"
                    class="w-12 h-6 rounded-full p-1 transition-all duration-300 flex items-center"
                    :class="
                      form.tiene_oferta_valor
                        ? 'bg-emerald-500 justify-end'
                        : 'bg-slate-200 justify-start'
                    "
                  >
                    <div class="w-4 h-4 rounded-full bg-white shadow-sm"></div>
                  </button>
                </div>

                <div
                  v-if="form.tiene_oferta_valor"
                  class="animate-in fade-in slide-in-from-top-2"
                >
                  <FormInput
                    label="Descripción de la Oferta"
                    type="text"
                    v-model="form.oferta_valor"
                    icon="stars"
                    placeholder="Ej: 20% de descuento por pronto pago..."
                    :activeColor="selectedArea.color_hex_principal"
                    :max="100"
                  />
                </div>
              </div>
            </div>

            <div v-if="currentStep === 4" class="space-y-6 animate-in">
              <div
                class="flex items-center justify-between border-b border-slate-100 pb-2"
              >
                <h4
                  class="text-[14px] font-black text-slate-400 uppercase tracking-widest flex items-center gap-2"
                >
                  <Palette class="w-4 h-4" /> Personalización Gráfica y Estructura
                </h4>
              </div>

              <div class="flex flex-col xl:flex-row gap-6 min-h-[460px]">
                <div
                  class="w-full xl:w-5/12 space-y-5 max-h-[500px] overflow-y-auto pr-1 custom-scroll"
                >
                  <div
                    class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-sm space-y-3"
                  >
                    <label
                      class="text-[10px] font-black uppercase tracking-widest text-slate-400 flex items-center gap-1.5"
                    >
                      <Columns class="w-3.5 h-3.5" /> 1. Distribución de la Plantilla
                    </label>
                    <div
                      class="grid grid-cols-2 gap-2 bg-slate-50 p-1 rounded-xl border border-slate-100"
                    >
                      <button
                        @click="form.estilo_plantilla = 'clasico'"
                        type="button"
                        :class="
                          form.estilo_plantilla === 'clasico'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Clásica
                      </button>
                      <button
                        @click="form.estilo_plantilla = 'invertido'"
                        type="button"
                        :class="
                          form.estilo_plantilla === 'invertido'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Invertida
                      </button>
                      <button
                        @click="form.estilo_plantilla = 'minimalista'"
                        type="button"
                        :class="
                          form.estilo_plantilla === 'minimalista'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Apilada
                      </button>
                      <button
                        @click="form.estilo_plantilla = 'moderno'"
                        type="button"
                        :class="
                          form.estilo_plantilla === 'moderno'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Moderna (Ancha)
                      </button>
                    </div>
                  </div>

                  <div
                    class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-sm space-y-3"
                  >
                    <label
                      class="text-[10px] font-black uppercase tracking-widest text-slate-400 flex items-center gap-1.5"
                    >
                      <List class="w-3.5 h-3.5" /> 2. Diseño del Temario (Módulos)
                    </label>
                    <div
                      class="grid grid-cols-2 gap-2 bg-slate-50 p-1 rounded-xl border border-slate-100"
                    >
                      <button
                        @click="form.estilo_temario = 'lista'"
                        type="button"
                        :class="
                          form.estilo_temario === 'lista'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Lista Completa
                      </button>
                      <button
                        @click="form.estilo_temario = 'cuadricula'"
                        type="button"
                        :class="
                          form.estilo_temario === 'cuadricula'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Dos Columnas
                      </button>
                      <button
                        @click="form.estilo_temario = 'tarjetas'"
                        type="button"
                        :class="
                          form.estilo_temario === 'tarjetas'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Tarjetas
                      </button>
                      <button
                        @click="form.estilo_temario = 'compacto'"
                        type="button"
                        :class="
                          form.estilo_temario === 'compacto'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Compacto
                      </button>
                    </div>
                  </div>

                  <div
                    class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-sm space-y-3"
                  >
                    <label
                      class="text-[10px] font-black uppercase tracking-widest text-slate-400 flex items-center gap-1.5"
                    >
                      <SquareSquare class="w-3.5 h-3.5" /> 3. Formato del Equipo Académico
                    </label>
                    <div
                      class="grid grid-cols-2 gap-2 bg-slate-50 p-1 rounded-xl border border-slate-100"
                    >
                      <button
                        @click="form.estilo_expertos = 'lista'"
                        type="button"
                        :class="
                          form.estilo_expertos === 'lista'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Filas Detalladas
                      </button>
                      <button
                        @click="form.estilo_expertos = 'tarjetas'"
                        type="button"
                        :class="
                          form.estilo_expertos === 'tarjetas'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Grilla Avatares
                      </button>
                      <button
                        @click="form.estilo_expertos = 'pildoras'"
                        type="button"
                        :class="
                          form.estilo_expertos === 'pildoras'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Píldoras
                      </button>
                      <button
                        @click="form.estilo_expertos = 'minimalista'"
                        type="button"
                        :class="
                          form.estilo_expertos === 'minimalista'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Solo Texto
                      </button>
                    </div>
                  </div>

                  <div
                    class="bg-white p-4 rounded-2xl border border-slate-200/80 shadow-sm space-y-3"
                  >
                    <label
                      class="text-[10px] font-black uppercase tracking-widest text-slate-400 flex items-center gap-1.5"
                    >
                      <LayoutGrid class="w-3.5 h-3.5" /> 4. Caja de Conversión (Precios)
                    </label>
                    <div
                      class="grid grid-cols-2 gap-2 bg-slate-50 p-1 rounded-xl border border-slate-100 mb-4"
                    >
                      <button
                        @click="form.estilo_card = 'minimalista'"
                        type="button"
                        :class="
                          form.estilo_card === 'minimalista'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Gris Oscuro
                      </button>
                      <button
                        @click="form.estilo_card = 'destacado'"
                        type="button"
                        :class="
                          form.estilo_card === 'destacado'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Gradiente
                      </button>
                      <button
                        @click="form.estilo_card = 'glass'"
                        type="button"
                        :class="
                          form.estilo_card === 'glass'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Glassmorphism
                      </button>
                      <button
                        @click="form.estilo_card = 'neon'"
                        type="button"
                        :class="
                          form.estilo_card === 'neon'
                            ? 'bg-white text-slate-800 shadow-sm ring-1 ring-slate-200'
                            : 'text-slate-400 hover:text-slate-600'
                        "
                        class="py-2 rounded-lg text-[11px] font-bold transition-all text-center"
                      >
                        Borde Neón
                      </button>
                    </div>
                  </div>

                  <div
                    class="relative overflow-hidden p-4 rounded-2xl border-2 border-dashed flex flex-col items-center justify-center min-h-[90px] transition-all duration-300 group cursor-pointer"
                    :class="
                      previewImageUrl
                        ? 'border-emerald-300 bg-emerald-50/30'
                        : 'border-slate-200 bg-slate-50/50 hover:bg-slate-50'
                    "
                  >
                    <img
                      v-if="previewImageUrl"
                      :src="previewImageUrl"
                      class="absolute inset-0 w-full h-full object-cover opacity-10 mix-blend-multiply"
                    />
                    <input
                      type="file"
                      @input="form.imagen_relacionada = $event.target.files[0]"
                      id="banner-up"
                      class="hidden"
                      accept="image/*"
                    />
                    <label
                      for="banner-up"
                      class="cursor-pointer flex flex-col items-center relative z-10 w-full justify-center"
                    >
                      <span
                        class="text-[11px] font-black uppercase tracking-widest"
                        :class="previewImageUrl ? 'text-emerald-700' : 'text-slate-600'"
                      >
                        {{
                          previewImageUrl
                            ? "✓ Banner Cargado (Click para cambiar)"
                            : "Subir Banner Principal"
                        }}
                      </span>
                    </label>
                  </div>

                  <div
                    class="relative overflow-hidden p-4 rounded-2xl border-2 border-dashed flex flex-col items-center justify-center min-h-[90px] transition-all duration-300 group cursor-pointer"
                    :class="
                      previewMovilUrl
                        ? 'border-emerald-300 bg-emerald-50/30'
                        : 'border-slate-200 bg-slate-50/50 hover:bg-slate-50'
                    "
                    data-banner-movil
                  >
                    <img
                      v-if="previewMovilUrl"
                      :src="previewMovilUrl"
                      class="absolute inset-0 w-full h-full object-cover opacity-10 mix-blend-multiply"
                    />
                    <input
                      type="file"
                      @input="form.imagen_movil = $event.target.files[0]"
                      id="banner-movil-up"
                      class="hidden"
                      accept="image/*"
                    />
                    <label
                      for="banner-movil-up"
                      class="cursor-pointer flex flex-col items-center relative z-10 w-full justify-center text-center"
                    >
                      <span
                        class="text-[11px] font-black uppercase tracking-widest"
                        :class="previewMovilUrl ? 'text-emerald-700' : 'text-slate-600'"
                      >
                        {{
                          previewMovilUrl
                            ? "✓ Banner para celular (Click para cambiar)"
                            : "Subir banner para celular (opcional)"
                        }}
                      </span>
                      <span class="text-[10px] text-slate-400 mt-1">
                        Versión vertical del arte. Si no se sube, se usa el banner principal.
                      </span>
                    </label>
                    <p v-if="form.errors.imagen_movil" class="text-[10px] font-bold text-red-500 mt-1">
                      {{ form.errors.imagen_movil }}
                    </p>
                  </div>
                </div>

                <div
                  class="w-full xl:w-7/12 bg-slate-900 rounded-3xl p-5 shadow-inner border border-slate-800 flex flex-col relative overflow-hidden group"
                >
                  <div
                    class="flex items-center justify-between border-b border-slate-800 pb-3 mb-4 shrink-0"
                  >
                    <div class="flex gap-1.5">
                      <span class="w-2.5 h-2.5 rounded-full bg-rose-500/80"></span>
                      <span class="w-2.5 h-2.5 rounded-full bg-amber-500/80"></span>
                      <span class="w-2.5 h-2.5 rounded-full bg-emerald-500/80"></span>
                    </div>
                    <div
                      class="px-4 py-0.5 bg-slate-800 rounded-lg text-[9px] font-mono text-slate-400 tracking-tight select-none"
                    >
                      fycconsultores.com/evento-live-preview
                    </div>
                    <div class="w-8"></div>
                  </div>

                  <div
                    class="flex-1 flex gap-3 transition-all duration-500 p-1 rounded-xl"
                    :class="{
                      'flex-row': form.estilo_plantilla === 'clasico',
                      'flex-row-reverse': form.estilo_plantilla === 'invertido',
                      'flex-col overflow-y-auto no-scrollbar':
                        form.estilo_plantilla === 'minimalista',
                      'flex-row items-start': form.estilo_plantilla === 'moderno',
                    }"
                  >
                    <div
                      class="transition-all duration-500 flex flex-col gap-3"
                      :class="
                        form.estilo_plantilla === 'minimalista'
                          ? 'w-full'
                          : form.estilo_plantilla === 'moderno'
                          ? 'w-2/3'
                          : 'w-7/12'
                      "
                    >
                      <div
                        class="bg-slate-800/60 border border-slate-700/50 rounded-2xl p-3 flex-1 flex flex-col gap-3"
                      >
                        <div
                          class="flex items-center gap-1.5 border-b border-slate-700/40 pb-2"
                        >
                          <div
                            class="w-3.5 h-3.5 rounded bg-rose-500/20 flex items-center justify-center text-[8px] font-black text-rose-400"
                          >
                            T
                          </div>
                          <span
                            class="text-[9px] font-black uppercase text-slate-300 tracking-widest"
                            >Contenido Temático</span
                          >
                        </div>

                        <div
                          v-if="form.estilo_temario === 'lista'"
                          class="space-y-2.5 animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 3"
                            :key="i"
                            class="p-2 bg-slate-800/40 border border-slate-700/30 rounded-xl space-y-1.5"
                          >
                            <div class="w-1/2 h-2 bg-slate-600 rounded-full"></div>
                            <div
                              class="w-11/12 h-1.5 bg-slate-700 rounded-full opacity-40"
                            ></div>
                            <div
                              class="w-4/5 h-1.5 bg-slate-700 rounded-full opacity-40"
                            ></div>
                          </div>
                        </div>

                        <div
                          v-else-if="form.estilo_temario === 'cuadricula'"
                          class="grid grid-cols-2 gap-2 animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 4"
                            :key="i"
                            class="p-2 bg-slate-800/40 border border-slate-700/30 rounded-xl space-y-1.5"
                          >
                            <div class="w-4/5 h-2 bg-slate-600 rounded-full"></div>
                            <div
                              class="w-11/12 h-1.5 bg-slate-700 rounded-full opacity-40"
                            ></div>
                          </div>
                        </div>

                        <div
                          v-else-if="form.estilo_temario === 'tarjetas'"
                          class="grid grid-cols-2 gap-2 animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 4"
                            :key="i"
                            class="p-2 bg-slate-700 border-b-2 rounded-xl space-y-2 shadow-sm"
                            :style="{
                              borderBottomColor: selectedArea.color_hex_principal,
                            }"
                          >
                            <div
                              class="w-3 h-3 rounded-full opacity-40"
                              :style="{
                                backgroundColor: selectedArea.color_hex_principal,
                              }"
                            ></div>
                            <div class="w-full h-1.5 bg-slate-500 rounded-full"></div>
                            <div
                              class="w-3/4 h-1 bg-slate-600 rounded-full opacity-50"
                            ></div>
                          </div>
                        </div>

                        <div
                          v-else-if="form.estilo_temario === 'compacto'"
                          class="space-y-1 animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 5"
                            :key="i"
                            class="p-1.5 bg-slate-800/20 border-b border-slate-700/30 flex items-center gap-2"
                          >
                            <div class="w-1.5 h-1.5 rounded-full bg-slate-500"></div>
                            <div
                              class="flex-1 h-1.5 bg-slate-600 rounded-full opacity-60"
                            ></div>
                          </div>
                        </div>
                      </div>
                    </div>

                    <div
                      class="flex gap-3 transition-all duration-500"
                      :class="
                        form.estilo_plantilla === 'minimalista'
                          ? 'w-full flex-col lg:flex-row'
                          : form.estilo_plantilla === 'moderno'
                          ? 'w-1/3 flex-col'
                          : 'w-5/12 flex-col'
                      "
                    >
                      <div
                        class="bg-slate-800/60 border border-slate-700/50 rounded-2xl p-3 flex-1 flex flex-col gap-2.5"
                      >
                        <div
                          class="flex items-center gap-1.5 border-b border-slate-700/40 pb-2"
                        >
                          <div
                            class="w-3.5 h-3.5 rounded bg-amber-500/20 flex items-center justify-center text-[8px] font-black text-amber-400"
                          >
                            E
                          </div>
                          <span
                            class="text-[9px] font-black uppercase text-slate-300 tracking-widest"
                            >Equipo Académico</span
                          >
                        </div>

                        <div
                          v-if="form.estilo_expertos === 'lista'"
                          class="space-y-2 animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 2"
                            :key="i"
                            class="flex items-center gap-2 bg-slate-800/30 p-1.5 rounded-xl border border-slate-700/30"
                          >
                            <div class="w-7 h-7 bg-slate-600 rounded-lg shrink-0"></div>
                            <div class="flex-1 space-y-1">
                              <div class="w-2/3 h-1.5 bg-slate-500 rounded-full"></div>
                              <div
                                class="w-1/2 h-1 bg-slate-600 rounded-full opacity-50"
                              ></div>
                            </div>
                          </div>
                        </div>

                        <div
                          v-else-if="form.estilo_expertos === 'tarjetas'"
                          class="grid grid-cols-2 gap-2 py-1 justify-items-center animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 2"
                            :key="i"
                            class="flex flex-col items-center gap-1 bg-slate-800/40 p-2 rounded-xl border border-slate-700/20 w-full"
                          >
                            <div
                              class="w-8 h-8 rounded-full bg-slate-600 border border-slate-500 shadow-sm"
                            ></div>
                            <div class="w-3/4 h-1 bg-slate-500 rounded-full"></div>
                          </div>
                        </div>

                        <div
                          v-else-if="form.estilo_expertos === 'pildoras'"
                          class="flex flex-wrap gap-1.5 py-1 animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 4"
                            :key="i"
                            class="flex items-center gap-1.5 bg-slate-700/50 rounded-full p-1 pr-2 border border-slate-600/30"
                          >
                            <div class="w-4 h-4 rounded-full bg-slate-500"></div>
                            <div class="w-6 h-1 bg-slate-400 rounded-full"></div>
                          </div>
                        </div>

                        <div
                          v-else-if="form.estilo_expertos === 'minimalista'"
                          class="divide-y divide-slate-700/40 animate-in fade-in duration-300"
                        >
                          <div
                            v-for="i in 3"
                            :key="i"
                            class="py-1.5 flex items-center gap-2"
                          >
                            <div class="w-2 h-2 bg-slate-600 rounded-sm"></div>
                            <div class="w-3/4 h-1 bg-slate-500 rounded-full"></div>
                          </div>
                        </div>
                      </div>

                      <div
                        class="rounded-2xl p-3 transition-all duration-500 flex flex-col justify-between shrink-0"
                        :class="[
                          form.estilo_plantilla === 'minimalista'
                            ? 'w-full lg:w-1/2 h-auto'
                            : 'h-40',
                          form.estilo_card === 'destacado'
                            ? 'bg-gradient-to-br from-slate-800 to-slate-950 border border-slate-700'
                            : form.estilo_card === 'glass'
                            ? 'bg-slate-800/30 backdrop-blur-md border border-white/10'
                            : form.estilo_card === 'neon'
                            ? 'bg-slate-950 border border-slate-600 shadow-lg'
                            : 'bg-slate-800/40 border border-slate-700/30',
                        ]"
                        :style="
                          form.estilo_card === 'neon'
                            ? `box-shadow: 0 0 15px ${selectedArea.color_hex_principal}40; border-color: ${selectedArea.color_hex_principal}80`
                            : ''
                        "
                      >
                        <div class="space-y-1.5">
                          <div class="flex justify-between items-center">
                            <div
                              class="w-12 h-3 bg-slate-600 rounded-full opacity-60"
                            ></div>
                            <div
                              class="w-6 h-3 rounded-full opacity-40"
                              :style="{
                                backgroundColor: selectedArea.color_hex_principal,
                              }"
                            ></div>
                          </div>
                          <div
                            class="w-24 h-4 bg-slate-400 rounded-md mt-1 animate-pulse"
                          ></div>
                        </div>

                        <div
                          class="w-full h-7 rounded-xl flex items-center justify-center text-[10px] font-black uppercase text-white tracking-widest mt-3 opacity-90 transition-colors"
                          :style="{ backgroundColor: selectedArea.color_hex_principal }"
                        >
                          Inscribirme
                        </div>
                      </div>
                    </div>
                  </div>

                  <div
                    class="absolute right-3 bottom-3 text-[9px] text-slate-700 font-mono tracking-tight pointer-events-none select-none"
                  >
                    FYC Public Engine v2.1
                  </div>
                </div>
              </div>

              <div class="flex w-full items-center">
                <div
                  class="grid grid-cols-1 gap-6 pt-2 w-full"
                  :class="
                    form.tipo_evento === 'CI_CNG' ? 'md:grid-cols-3' : 'md:grid-cols-2'
                  "
                >
                  <FormInput
                    label="Url de inscripción"
                    type="text"
                    v-model="form.url_formulario_inscripcion"
                    icon="link"
                    placeholder="https://docs.google.com/..."
                    :max="250"
                    :activeColor="selectedArea.color_hex_principal"
                    required
                    :error="form.errors.url_formulario_inscripcion"
                  />

                  <FormInput
                    :label="
                      form.tipo_evento === 'CI_CNG'
                        ? 'Folleto Curso Intensivo'
                        : sinCosto
                        ? 'Documento soporte (Folleto, opcional)'
                        : 'Documento soporte (Folleto)'
                    "
                    type="file"
                    v-model="form.url_folleto"
                    icon="upload_file"
                    :placeholder="
                      form.tipo_evento === 'CI_CNG'
                        ? 'PDF del Curso'
                        : 'Subir PDF descriptivo'
                    "
                    :activeColor="selectedArea.color_hex_principal"
                    :required="!sinCosto"
                    :error="form.errors.url_folleto"
                  />

                  <FormInput
                    v-if="form.tipo_evento === 'CI_CNG'"
                    label="Folleto Congreso"
                    type="file"
                    v-model="form.url_folleto_secundario"
                    icon="upload_file"
                    placeholder="PDF del Congreso"
                    :activeColor="selectedArea.color_hex_principal"
                    required
                    :error="form.errors.url_folleto_secundario"
                  />
                </div>
              </div>

              <FormInput
                label="Comercial encargado"
                type="select"
                v-model="form.organizador_id"
                :options="organizador"
                icon="people"
                :activeColor="selectedArea.color_hex_principal"
                required
                :error="form.errors.organizador_id"
              />
            </div>
          </div>
        </div>
      </div>
    </template>
  </BaseStepperModal>
</template>

<style scoped>
.no-scrollbar::-webkit-scrollbar {
  display: none;
}

.custom-scroll::-webkit-scrollbar {
  width: 4px;
}
.custom-scroll::-webkit-scrollbar-thumb {
  background: #cbd5e1;
  border-radius: 10px;
}

.animate-in {
  animation: slideIn 0.5s cubic-bezier(0.16, 1, 0.3, 1) forwards;
}

@keyframes slideIn {
  from {
    opacity: 0;
    transform: translateY(15px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

/* Efecto para el simulador */
.simulator-glow {
  box-shadow: 0 0 40px rgba(0, 0, 0, 0.1);
}
</style>
