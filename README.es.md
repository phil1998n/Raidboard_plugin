<img src="docs/icon.png" width="96" alt="">

# Plugin Raidboard para Unraid

[English](README.md) | [Deutsch](README.de.md) | Español

Complemento opcional de la app Raidboard para [iPhone](https://github.com/phil1998n/Raidboard/tree/ios) y [Android](https://github.com/phil1998n/Raidboard). La app también funciona sin él.

[![Ko-fi](https://img.shields.io/badge/Ko--fi-apoyar-FF5E5B?logo=kofi&logoColor=white)](https://ko-fi.com/phil1998n)

<p>
<img src="docs/images/es/plans.webp" width="32%" alt="Acciones programadas">
<img src="docs/images/es/history.webp" width="32%" alt="Historial">
<img src="docs/images/es/hardware.webp" width="32%" alt="Ventiladores, tarjeta gráfica y ZFS">
</p>
<img src="docs/images/es/unraid.webp" width="97%" alt="Página de ajustes en Unraid">

<sub>Las imágenes muestran datos inventados.</sub>

> Probado en una réplica con la interfaz web original de Unraid (7.2 a 7.4) y en uso en un servidor real con 7.4.1. **En Android necesita la app a partir de la versión 1.2: [descargar](https://github.com/phil1998n/Raidboard/releases/latest).** Las versiones anteriores de la app ignoran el plugin.

- **Mensajes instantáneos (Android):** reenvía las notificaciones de Unraid al teléfono, cifradas de extremo a extremo
- **Valores SMART** sin despertar los discos en reposo
- **Actualizaciones de plugins disponibles**, según la comprobación del propio Unraid
- **Historial** de procesador, memoria, temperaturas y espacio usado de hasta ocho semanas
- **Ventiladores, tarjetas gráficas y ZFS**
- **Acciones programadas:** iniciar, detener o reiniciar contenedores, reiniciar o apagar el servidor
- **Encontrar el servidor en la red local**, desactivado al principio
- **Panel** en el dashboard y página de ajustes en español, inglés y alemán

No abre ningún puerto, no ejecuta ningún servicio permanente y no modifica ningún archivo de Unraid. Más información en [SECURITY.md](SECURITY.md) (en inglés).

## Instalación

1. En Unraid, busca *Raidboard* en *Apps* e instálalo. O abre *Plugins → Install Plugin*, pega esta dirección e instala:

   ```
   https://raw.githubusercontent.com/phil1998n/Raidboard_plugin/main/raidboard.plg
   ```
2. Para los mensajes instantáneos, marca «Agentes» en los ajustes de notificaciones de Unraid.
   Deja activadas allí las advertencias, porque un reinicio o apagado se anuncia como advertencia.
3. Instala la app [Raidboard](https://github.com/phil1998n/Raidboard), en Android versión 1.2 o posterior, y conéctala con tu servidor. Todo lo que añade el plugin está en la app, en *Ajustes → Plugin Raidboard*.

Requiere Unraid 7.2 o posterior. Unraid encuentra las actualizaciones por sí mismo. Instalar encima de una versión anterior conserva los ajustes, quitar el plugin los borra.

## Apoyar el proyecto

El plugin y la app son gratuitos y no tienen publicidad. Si te gustan, puedes invitarme a un café en **[Ko-fi](https://ko-fi.com/phil1998n)**.
Es voluntario y no desbloquea nada: todas las funciones son gratuitas.

## Licencia

[GPL-3.0-only](LICENSE), Copyright (C) 2026 Philipp Niebler. Unraid® es una marca registrada de Lime Technology, Inc. Este proyecto no está afiliado a Lime Technology.
