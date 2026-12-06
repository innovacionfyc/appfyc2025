// Espejo mínimo de App\Support\Eventos\VigenciaEvento para actualizar la pantalla sin recargar.
// Las fechas se guardan como hora local de Colombia (UTC-5, sin horario de verano).

export const instanteColombia = (fecha) => {
  const partes = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/.exec(fecha ?? "");
  if (!partes) return null;
  const instante = Date.parse(`${partes[1]}T${partes[2]}:00-05:00`);
  return Number.isNaN(instante) ? null : instante;
};

export const haFinalizado = (evento, ahora = Date.now()) => {
  const fin = instanteColombia(evento?.fecha_hora_fin || evento?.fecha_hora_inicio);
  return fin !== null && ahora >= fin;
};

export const ESTADO_ARCHIVADO = 5;

export const esSuperAdmin = (usuario) => usuario?.perfil_organizador?.rol?.slug === "super-admin";
