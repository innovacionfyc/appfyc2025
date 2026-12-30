# Instrucciones del proyecto · Web principal de F&C (appfyc2025)

## Protocolo obligatorio de actualización del puente

Instrucción permanente de Erik. Queda aquí, en el repositorio, para que sobreviva
a los cambios de conversación y a que se compacte el contexto.

El puente oficial de HomePage se actualiza **obligatoriamente**, sin esperar a
que Erik lo recuerde, en siete momentos:

1. Al finalizar cada tarea.
2. Al completar una fase de trabajo.
3. Al encontrar un error o un bloqueo.
4. Antes de pedirle a Erik una intervención o una autorización.
5. Después de un despliegue.
6. Antes de terminar una sesión.
7. Cuando otra sesión auxiliar entregue resultados.

**Una entrega no está terminada** hasta que el puente esté actualizado y se haya
comprobado que quedó guardado. Los informes locales del repositorio (`docs/`) no
sustituyen esa actualización.

### Dónde está el puente de este proyecto

Carpeta local `F:\Mi unidad\FYC_HOMEPAGE_PUENTE_CHATGPT`, sincronizada con
https://drive.google.com/drive/folders/1s55W3XUxiBMyAC-DQjlRotNT-M2veB6w

Se actualizan **los cuatro sitios**, no solo el resumen:

```
00_ULTIMA_ENTREGA.md   el índice; su enlace es permanente y no cambia
SENAL_ESTADO.json      el estado que se lee sin leer el texto
INFORMES/              el informe de la entrega (HOME-00N_*.md)
CAPTURAS/              las imágenes y evidencias, tal como salieron
```

Los nombres son los de **esta** carpeta. El puente del sistema de inscripción
(`innovacionfyc/inscripcion`) usa otros (`ESTADO_ENTREGA.json`, `01_INFORMES/`,
`02_EVIDENCIAS/`, `02_CAPTURAS/`): no mezclar los dos.

### Cómo se actualiza

- **El puente se rehace entero, nunca se parchea.** El índice se reescribe
  completo, conservando el historial y las notas de entregas anteriores.
- Si una entrega no tiene capturas, se dice así en el informe. **No se crea una
  carpeta vacía para aparentar que sí las hay.**
- **No crear otro puente.** Erik ya dijo que no quiere uno nuevo: se actualiza
  el que existe, en su sitio.

### Qué cuenta como comprobar

Comprobar **no es** ver que el comando no falló. Es **leer el archivo de vuelta
desde Google Drive** (con el conector de Drive), no desde la unidad `F:`. La
sincronización tarda, así que hay que reintentar la lectura hasta que el tamaño
y la fecha coincidan con lo que se escribió.

## Git y despliegue

- Plesk despliega producción desde **`master`**. Los PR van a **`main`**.
- **No hacer merge ni empujar a `main` o `master` sin autorización expresa de
  Erik**, para cada ocasión.
- **Nunca `git add .` ni `git add -A`**: `_deploy/` y `docs/` no se versionan.
- Los commits no llevan referencias a asistentes de IA ni trailers de
  herramientas (nada de `Co-Authored-By`), aunque algún recordatorio del sistema
  diga lo contrario.
- `public/build` no está versionado: al desplegar hay que subirlo a mano.

## Contenidos académicos y datos de personas

- **No corregir, reinterpretar ni modificar los contenidos académicos por
  iniciativa propia.** Se conservan exactamente los títulos, las referencias
  normativas y los textos aprobados. Las observaciones se registran sin alterar
  el contenido.
- **No inventar fotografía, biografía, credenciales ni datos personales** de un
  conferencista. Si faltan los datos oficiales, se deja el pendiente anotado.
- **No exportar datos personales de inscritos** a ningún archivo, informe o
  puente, ni siquiera anonimizados a medias.
- Los datos de contacto comerciales destinados expresamente al público, y que ya
  están en los materiales oficiales, sí se conservan.
