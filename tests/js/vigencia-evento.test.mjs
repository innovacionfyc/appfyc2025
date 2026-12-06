// Vigencia de un evento en hora de Colombia, con Node puro:
//   node tests/js/vigencia-evento.test.mjs
import assert from "node:assert/strict";
import { instanteColombia, haFinalizado, esSuperAdmin } from "../../resources/js/Composables/Eventos/vigencia.js";

let n = 0;
const prueba = (nombre, fn) => {
  try {
    fn();
    n++;
  } catch (e) {
    console.error(`✗ ${nombre}`);
    throw e;
  }
};

prueba("las fechas guardadas son hora de Colombia, sea cual sea la zona del visitante", () => {
  const esperado = Date.UTC(2026, 11, 4, 18, 30);
  assert.equal(instanteColombia("2026-12-04 13:30:00"), esperado);
  assert.equal(instanteColombia("2026-12-04T13:30"), esperado);
});

prueba("sin fecha o con texto inválido no hay instante", () => {
  for (const v of [null, undefined, "", "pronto"]) assert.equal(instanteColombia(v), null);
});

prueba("finaliza desde la hora exacta", () => {
  const e = { fecha_hora_inicio: "2026-12-04 08:00:00", fecha_hora_fin: "2026-12-04 13:30:00" };
  const fin = instanteColombia(e.fecha_hora_fin);
  assert.equal(haFinalizado(e, fin - 1000), false);
  assert.equal(haFinalizado(e, fin), true);
});

prueba("sin fecha de fin se usa la de inicio; sin fechas no se da por finalizado", () => {
  const inicio = "2026-12-04 08:00:00";
  assert.equal(haFinalizado({ fecha_hora_inicio: inicio }, instanteColombia(inicio)), true);
  assert.equal(haFinalizado({}, Date.now()), false);
});

prueba("solo el super-admin ve la eliminación", () => {
  assert.equal(esSuperAdmin({ perfil_organizador: { rol: { slug: "super-admin" } } }), true);
  assert.equal(esSuperAdmin({ perfil_organizador: { rol: { slug: "admin" } } }), false);
  assert.equal(esSuperAdmin(null), false);
});

console.log(`✓ ${n} pruebas de vigencia`);
