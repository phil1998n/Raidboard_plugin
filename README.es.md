# Plugin Raidboard para Unraid

[English](README.md) | [Deutsch](README.de.md) | Español

Complemento opcional de la app Android [Raidboard](https://github.com/phil1998n/Raidboard). La app también funciona sin él.

> **Primera versión.** Probada en una réplica con la interfaz web original de Unraid (7.2 a 7.4) y en uso en un servidor real con 7.4.1. **Necesita la versión 1.2 de la app, que todavía no está publicada.** Las versiones anteriores de la app ignoran el plugin.

- **Mensajes instantáneos:** reenvía las notificaciones de Unraid al teléfono, cifradas de extremo a extremo
- **Valores SMART** sin despertar los discos en reposo
- **Actualizaciones de plugins disponibles**, según la comprobación del propio Unraid
- **Historial** de procesador, memoria, temperaturas y espacio usado de hasta ocho semanas
- **Ventiladores, tarjetas gráficas y ZFS**
- **Acciones programadas:** iniciar, detener o reiniciar contenedores, reiniciar o apagar el servidor
- **Encontrar el servidor en la red local**, desactivado al principio
- **Panel** en el dashboard y página de ajustes en español, inglés y alemán

No abre ningún puerto, no ejecuta ningún servicio permanente y no modifica ningún archivo de Unraid. Más información en [SECURITY.md](SECURITY.md) (en inglés).

## Instalación

1. En Unraid, abre *Plugins → Install Plugin*, pega esta dirección e instala:

   ```
   https://raw.githubusercontent.com/phil1998n/Raidboard_plugin/main/raidboard.plg
   ```
2. Para los mensajes instantáneos, marca «Agentes» en los ajustes de notificaciones de Unraid.
3. Instala la app [Raidboard](https://github.com/phil1998n/Raidboard), versión 1.2 o posterior, y conéctala con tu servidor. Todo lo que añade el plugin está en la app, en *Ajustes → Plugin Raidboard*.

Requiere Unraid 7.2 o posterior. Unraid encuentra las actualizaciones por sí mismo. Instalar encima de una versión anterior conserva los ajustes, quitar el plugin los borra.

## Licencia

[GPL-3.0-only](LICENSE), Copyright (C) 2026 Philipp Niebler. Unraid® es una marca registrada de Lime Technology, Inc. Este proyecto no está afiliado a Lime Technology.
