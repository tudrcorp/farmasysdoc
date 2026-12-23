/*
 * Catálogo de emojis de las bandejas WhatsApp (IntegraCorp y Farmadoc). Mismo archivo en los dos sistemas.
 * Cada emoji lleva palabras en español para el buscador. Se carga una sola vez por página (@assets).
 */
window.tdgEmojis = [
  { key: 'atencion', label: 'Atención', icon: '⭐', items: [
    ['👋', 'hola saludo mano adios chao'], ['🙏', 'gracias por favor rezar agradecer'], ['😊', 'sonrisa feliz amable contento'],
    ['🙂', 'sonrisa leve bien'], ['👍', 'ok bien listo perfecto pulgar arriba si'], ['👌', 'ok perfecto excelente'],
    ['✅', 'listo hecho confirmado check si correcto aprobado'], ['❌', 'no error cancelado rechazado equis'],
    ['⚠️', 'atencion cuidado advertencia alerta importante'], ['❗', 'importante exclamacion urgente'],
    ['❓', 'pregunta duda interrogacion'], ['ℹ️', 'informacion info dato'], ['💊', 'pastilla medicamento medicina farmacia pildora'],
    ['💉', 'inyeccion vacuna jeringa'], ['🩺', 'medico doctor consulta estetoscopio'], ['📋', 'lista formulario planilla receta datos'],
    ['🧾', 'factura recibo comprobante ticket'], ['📦', 'pedido paquete caja envio'], ['🚚', 'envio camion delivery despacho'],
    ['🛵', 'moto delivery motorizado entrega'], ['📍', 'ubicacion direccion lugar punto mapa'], ['🏪', 'tienda farmacia sucursal local'],
    ['⏰', 'hora reloj alarma horario'], ['📅', 'fecha calendario dia cita'], ['💳', 'tarjeta pago debito credito punto'],
    ['💵', 'efectivo dinero dolares billete pago'], ['📲', 'telefono celular whatsapp pago movil mensaje'],
    ['📞', 'llamar llamada telefono'], ['🆗', 'ok listo'], ['⭐', 'estrella favorito importante'],
  ] },
  { key: 'caras', label: 'Caritas', icon: '😀', items: [
    ['😀', 'feliz contento sonrisa alegre'], ['😃', 'feliz alegre'], ['😄', 'risa feliz'], ['😁', 'sonrisa dientes feliz'],
    ['😅', 'nervioso risa sudor alivio'], ['😂', 'risa carcajada llorar de risa'], ['🤣', 'carcajada risa'], ['😊', 'sonrisa amable'],
    ['😇', 'angel inocente'], ['🙂', 'sonrisa'], ['😉', 'guino complice'], ['😍', 'encanta amor enamorado'], ['🥰', 'carino amor ternura'],
    ['😘', 'beso'], ['🤗', 'abrazo'], ['🤩', 'asombro genial estrellas'], ['🥳', 'fiesta celebrar cumpleanos'], ['😎', 'genial lentes'],
    ['🤔', 'pensar duda pensando'], ['😐', 'neutral serio'], ['😕', 'confundido'], ['🙁', 'triste'], ['😢', 'triste lagrima llorar'],
    ['😭', 'llorar mucho triste'], ['😮', 'sorpresa asombro'], ['😱', 'susto miedo grito'], ['😴', 'sueno dormir cansado'],
    ['🙄', 'fastidio ojos'], ['😬', 'incomodo nervioso'], ['🥺', 'por favor suplica tierno'], ['😡', 'enojado molesto bravo'],
    ['😷', 'mascarilla enfermo tapabocas'], ['🤒', 'fiebre enfermo termometro'], ['🤕', 'herido golpe vendaje'], ['🤧', 'gripe estornudo resfriado'],
  ] },
  { key: 'manos', label: 'Manos y personas', icon: '👍', items: [
    ['👋', 'hola adios saludo'], ['🙏', 'gracias por favor'], ['👍', 'bien ok si'], ['👎', 'mal no'], ['👌', 'perfecto ok'],
    ['👏', 'aplausos felicitaciones bravo'], ['🙌', 'celebrar hurra'], ['🤝', 'trato acuerdo apreton de manos'], ['✌️', 'paz victoria'],
    ['🤞', 'suerte dedos cruzados'], ['💪', 'fuerza animo'], ['👉', 'derecha senalar aqui'], ['👈', 'izquierda senalar'],
    ['👆', 'arriba senalar'], ['👇', 'abajo senalar'], ['✋', 'alto espera mano'], ['🫶', 'corazon manos carino'],
    ['❤️', 'corazon amor rojo'], ['💙', 'corazon azul'], ['💚', 'corazon verde'], ['💛', 'corazon amarillo'],
    ['🧑‍⚕️', 'medico doctor personal salud'], ['👩‍⚕️', 'doctora medica enfermera'], ['👨‍⚕️', 'doctor medico'], ['🧑‍💼', 'analista asesor oficina'],
    ['👶', 'bebe nino'], ['🧒', 'nino nina'], ['👵', 'abuela senora mayor'], ['👴', 'abuelo senor mayor'], ['🤰', 'embarazada'],
  ] },
  { key: 'salud', label: 'Salud', icon: '💊', items: [
    ['💊', 'pastilla medicamento medicina'], ['💉', 'inyeccion vacuna'], ['🩺', 'consulta medico'], ['🩹', 'curita vendaje herida'],
    ['🩸', 'sangre laboratorio examen'], ['🌡️', 'temperatura fiebre termometro'], ['🧪', 'laboratorio examen muestra'],
    ['🧬', 'genetica adn'], ['🦠', 'virus bacteria infeccion'], ['🏥', 'hospital clinica'], ['🚑', 'ambulancia emergencia'],
    ['🧴', 'crema locion frasco'], ['🧼', 'jabon limpieza'], ['😷', 'mascarilla'], ['🦷', 'diente odontologia dentista'],
    ['👁️', 'ojo vista oftalmologia'], ['🫁', 'pulmones respirar'], ['🫀', 'corazon cardiologia'], ['🧠', 'cerebro neurologia'],
    ['🦴', 'hueso traumatologia'], ['♿', 'discapacidad silla de ruedas'], ['🍼', 'tetero bebe leche'], ['🧓', 'adulto mayor'],
  ] },
  { key: 'entrega', label: 'Entrega y pagos', icon: '📦', items: [
    ['📦', 'pedido paquete'], ['🚚', 'envio camion despacho'], ['🛵', 'moto delivery'], ['🏍️', 'moto motorizado'], ['🚗', 'carro auto'],
    ['📍', 'ubicacion direccion'], ['🗺️', 'mapa ruta'], ['🏪', 'tienda farmacia'], ['🏠', 'casa hogar domicilio'], ['🏢', 'oficina edificio empresa'],
    ['⏰', 'hora horario'], ['⏳', 'espera tiempo proceso'], ['📅', 'fecha calendario'], ['🗓️', 'agenda calendario'],
    ['💳', 'tarjeta pago'], ['💵', 'efectivo dolares'], ['💰', 'dinero monto pago'], ['🪙', 'moneda'], ['🏦', 'banco transferencia'],
    ['🧾', 'factura recibo'], ['📲', 'pago movil celular'], ['📱', 'celular telefono'], ['📞', 'llamada'], ['📧', 'correo email'],
    ['💬', 'mensaje chat'], ['📝', 'nota escribir'], ['📄', 'documento hoja'], ['📎', 'adjunto clip archivo'], ['🔗', 'enlace link'],
  ] },
  { key: 'simbolos', label: 'Símbolos', icon: '✅', items: [
    ['✅', 'listo hecho'], ['☑️', 'marcado'], ['✔️', 'check correcto'], ['❌', 'no error'], ['⚠️', 'advertencia'], ['❗', 'importante'],
    ['❓', 'pregunta'], ['‼️', 'muy importante'], ['ℹ️', 'informacion'], ['🆗', 'ok'], ['🆕', 'nuevo'], ['🆓', 'gratis'],
    ['⭐', 'estrella'], ['🌟', 'brillante destacado'], ['✨', 'brillo nuevo'], ['🔥', 'fuego oferta'], ['💯', 'cien perfecto'],
    ['🔔', 'aviso campana recordatorio'], ['📌', 'fijar importante'], ['➡️', 'derecha siguiente'], ['⬅️', 'izquierda anterior'],
    ['⬆️', 'arriba'], ['⬇️', 'abajo'], ['🔴', 'rojo'], ['🟠', 'naranja'], ['🟡', 'amarillo'], ['🟢', 'verde disponible'],
    ['🔵', 'azul'], ['🎉', 'celebrar felicidades'], ['🎁', 'regalo'], ['🎂', 'cumpleanos torta'], ['🎄', 'navidad arbol'],
  ] },
];
