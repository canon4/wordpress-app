## Chat IA de compras

Chat flotante para compradores: responde dudas y convierte lo que describe el cliente en
un filtro de la tienda. Código en `includes/shopper/`, widget en `assets/*/shopper-chat.*`.

### Activación

1. **WooCommerce → Chat IA de compras**: marcar *Activado* (viene apagado) y llenar WhatsApp
   y la base de conocimiento (envíos, pagos, devoluciones: la IA solo responde con lo que haya ahí).
2. API key propia del chat (recomendado), en `wp-config.php`:
   `define( 'AMZ_AI_CHAT_API_KEY', '...' );`. Sin la constante usa la key y el proveedor del generador.
3. **Solo detrás de un proxy inverso (producción):** definir `AMZ_AI_IP_HEADER` como
   `HTTP_X_FORWARDED_FOR` (constante o variable de entorno) y configurar nginx con
   `proxy_set_header X-Forwarded-For $remote_addr;`. Sin esto todos los visitantes comparten
   IP y por tanto los mismos límites de uso.

### Historial

- Registrados: tabla `{prefix}amz_ai_chat`, borrado automático según los días de retención.
- Visitantes: `localStorage`; al iniciar sesión se importa a la cuenta.

### Tests

`tests/test04` a `test07` corren sin WordPress ni base de datos.
