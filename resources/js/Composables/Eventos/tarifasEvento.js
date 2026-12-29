// Tarifas que muestra la página pública de un evento.

// Lista general: cada tarifa con importe mayor que 0, con su etiqueta habitual.
const TARIFAS = [
  { label: "Jornada Completa", campo: "precio_jornada" },
  { label: "Jornada Presencial", campo: "precio_jornada_presencial" },
  { label: "Jornada Virtual", campo: "precio_jornada_virtual" },
  { label: "Seminario", campo: "precio_seminario" },
  { label: "Seminario Presencial", campo: "precio_seminario_presencial" },
  { label: "Seminario Streaming", campo: "precio_seminario_streaming" },
  { label: "Módulo Presencial", campo: "precio_modulo" },
  { label: "Módulo Virtual", campo: "precio_modulo_virtual" },
  { label: "Congreso Presencial", campo: "precio_cng" },
  { label: "Congreso Virtual", campo: "precio_cng_virtual" },
  { label: "Curso Intensivo Híbrido", campo: "precio_curso_intensivo_hibrido" },
  { label: "Curso Intensivo Virtual", campo: "precio_curso_intensivo_virtual" },
  { label: "Diplomado Híbrido", campo: "precio_diplomado_hibrido" },
  { label: "Diplomado Virtual", campo: "precio_diplomado_virtual" },
];

// Tipos con presentación comercial propia: en vez de la lista general se publican estas tarifas, en este
// orden y con estos nombres. Sirve para los productos que no se describen bien con la etiqueta genérica de
// su campo, y tiene un efecto buscado: al no recorrer la lista general, un importe que haya quedado de una
// configuración anterior del evento no se publica por accidente.
//
// Las jornadas de actualización se venden en cuatro opciones. Dos pueden costar lo mismo y aun así son
// productos distintos: la jornada virtual completa son sus módulos en días sucesivos; la de streaming es la
// transmisión en vivo de la presencial. Por eso cada una tiene su propio campo y su propio nombre.
const TARIFAS_POR_TIPO = {
  JOR_ACTUALIZACION: [
    { label: "Jornada virtual por módulos", campo: "precio_modulo_virtual" },
    { label: "Jornada virtual completa", campo: "precio_jornada_virtual" },
    { label: "Jornada completa por streaming", campo: "precio_jornada_streaming" },
    { label: "Jornada completa presencial", campo: "precio_jornada_presencial" },
  ],
};

// Tipos de tarifa única: solo se muestra su tarifa, con su propia etiqueta y sin indicar la
// modalidad, que se configura aparte. El importe es el guardado en cada evento.
const TARIFA_UNICA = {
  MODULO: { label: "Módulo", campo: "precio_modulo" },
};

const importe = (evento, campo) => parseFloat(evento?.[campo]) || 0;

// El precio del módulo se nombra «Módulo», sin modalidad, en el tipo de tarifa única MODULO y en la jornada con
// módulo (JOR_MOD) cuando el evento es virtual: ahí el módulo no es presencial. En las demás combinaciones conserva
// su etiqueta habitual («Módulo Presencial»).
export function moduloSinModalidad(tipo, modalidad) {
  return tipo === "MODULO" || (tipo === "JOR_MOD" && modalidad === "Virtual");
}

const etiqueta = (evento, { label, campo }) =>
  campo === "precio_modulo" && moduloSinModalidad(evento?.tipo_evento, evento?.modalidad) ? "Módulo" : label;

export function tarifasVisibles(evento) {
  const unica = TARIFA_UNICA[evento?.tipo_evento];
  const propias = TARIFAS_POR_TIPO[evento?.tipo_evento];
  const tarifas = unica ? [unica] : (propias ?? TARIFAS);

  return tarifas
    .map((tarifa) => ({ label: etiqueta(evento, tarifa), value: importe(evento, tarifa.campo) }))
    .filter((item) => item.value > 0);
}

// Etiqueta que acompaña al importe cuando el tipo tiene tarifa única (null en los demás casos,
// que siguen mostrando solo el importe).
export function etiquetaTarifaUnica(evento) {
  const unica = TARIFA_UNICA[evento?.tipo_evento];

  return unica && importe(evento, unica.campo) > 0 ? unica.label : null;
}
