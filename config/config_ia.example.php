<?php
  // Configuración de IA PROPIA DE ESTE EQUIPO (opcional). Copiar como config/config_ia.php
  // (no se versiona) y dejar solo las líneas que se quieran cambiar; el resto toma los valores
  // por defecto de config/config.php.
  //
  // Ejemplo: servidor SIN tarjeta de video (Ollama corre en CPU).
  define('OLLAMA_MODEL', 'qwen2.5:3b-instruct');   // modelo más liviano: ~2x más rápido en CPU
  define('IA_TIMEOUT_SEG', 180);                   // margen extra: la CPU tarda más que la GPU
?>
