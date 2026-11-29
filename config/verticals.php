<?php

/*
|--------------------------------------------------------------------------
| Industry packs
|--------------------------------------------------------------------------
| Ready-made starting points: a pipeline with its stages, custom contact fields, lost reasons, quick replies and one follow-up sequence.
| Every text is "English|Portuguese|Spanish". Applying a pack only ADDS what is missing (matched by name/key/shortcut), so it can be
| applied again, or after the account changed things, without duplicates or overwrites.
| stages: [name, kind(open|won|lost)]   fields: [key, label, type(text|number|date|select), options]   steps: [delay_minutes, text]
*/
return [
    'realestate' => [
        'name' => 'Real estate|Imobiliária|Inmobiliaria',
        'pipeline' => 'Property sales|Vendas de imóveis|Venta de inmuebles',
        'stages' => [['New lead|Novo lead|Nuevo lead', 'open'], ['Qualified|Qualificado|Calificado', 'open'], ['Visit scheduled|Visita agendada|Visita agendada', 'open'], ['Proposal|Proposta|Propuesta', 'open'], ['Closed|Fechado|Cerrado', 'won'], ['Lost|Perdido|Perdido', 'lost']],
        'fields' => [['interest', 'Interest|Interesse|Interés', 'select', ['Buy', 'Rent']], ['budget', 'Budget|Orçamento|Presupuesto', 'number', []], ['neighborhood', 'Neighborhood|Bairro|Barrio', 'text', []]],
        'lost_reasons' => ['Price too high|Preço alto|Precio alto', 'Bought elsewhere|Comprou em outro lugar|Compró en otro lugar', 'Financing denied|Financiamento negado|Financiamiento denegado'],
        'quick_replies' => [['visita', 'Schedule a visit|Agendar visita|Agendar visita', 'Hi! I can schedule a visit to the property. Which day and time suit you best?|Olá! Posso agendar uma visita ao imóvel. Qual dia e horário ficam melhores para você?|¡Hola! Puedo agendar una visita al inmueble. ¿Qué día y hora le conviene más?'], ['docs', 'Documents|Documentos|Documentos', 'To move forward I will need: ID, proof of income and proof of address.|Para avançarmos vou precisar de: documento de identidade, comprovante de renda e de endereço.|Para avanzar necesitaré: documento de identidad, comprobante de ingresos y de domicilio.']],
        'sequence' => ['After the visit|Pós-visita|Después de la visita', [[1440, 'Hi! How did you like the property? Any questions I can help with?|Olá! O que achou do imóvel? Posso ajudar com alguma dúvida?|¡Hola! ¿Qué le pareció el inmueble? ¿Puedo ayudarle con alguna duda?'], [4320, 'Just checking in: would you like to see other options similar to the one you visited?|Passando para saber: quer ver outras opções parecidas com a que você visitou?|Paso a consultar: ¿quiere ver otras opciones parecidas a la que visitó?']]],
    ],
    'clinic' => [
        'name' => 'Clinic|Clínica|Clínica',
        'pipeline' => 'Appointments|Agendamentos|Citas',
        'stages' => [['New contact|Novo contato|Nuevo contacto', 'open'], ['Evaluation booked|Avaliação marcada|Evaluación agendada', 'open'], ['Treatment proposed|Tratamento proposto|Tratamiento propuesto', 'open'], ['In treatment|Em tratamento|En tratamiento', 'won'], ['Gave up|Desistiu|Desistió', 'lost']],
        'fields' => [['insurance', 'Health plan|Convênio|Seguro', 'text', []], ['procedure', 'Procedure of interest|Procedimento de interesse|Procedimiento de interés', 'text', []], ['last_visit', 'Last visit|Última consulta|Última consulta', 'date', []]],
        'lost_reasons' => ['Price|Preço|Precio', 'No availability|Sem horário|Sin horario', 'Chose another clinic|Escolheu outra clínica|Eligió otra clínica'],
        'quick_replies' => [['agenda', 'Booking|Agendamento|Agenda', 'Hello! Which day and period (morning/afternoon) would you prefer for your appointment?|Olá! Qual dia e período (manhã/tarde) você prefere para a sua consulta?|¡Hola! ¿Qué día y periodo (mañana/tarde) prefiere para su cita?'], ['preparo', 'Preparation|Preparo|Preparación', 'Please arrive 10 minutes early and bring your ID and health plan card.|Chegue 10 minutos antes e traga documento e carteirinha do convênio.|Llegue 10 minutos antes y traiga su documento y tarjeta del seguro.']],
        'sequence' => ['Appointment reminder|Lembrete de consulta|Recordatorio de cita', [[60, 'Hi! This is a reminder of your appointment. Reply 1 to confirm or 2 to reschedule.|Olá! Lembrete da sua consulta. Responda 1 para confirmar ou 2 para remarcar.|¡Hola! Recordatorio de su cita. Responda 1 para confirmar o 2 para reagendar.'], [2880, 'We missed you at the appointment. Would you like to reschedule?|Sentimos sua falta na consulta. Quer remarcar?|Lo echamos de menos en la cita. ¿Desea reagendar?']]],
    ],
    'law' => [
        'name' => 'Law firm|Escritório de advocacia|Despacho jurídico',
        'pipeline' => 'Cases|Casos|Casos',
        'stages' => [['Inquiry|Consulta inicial|Consulta inicial', 'open'], ['Case analysis|Análise do caso|Análisis del caso', 'open'], ['Fee proposal|Proposta de honorários|Propuesta de honorarios', 'open'], ['Retained|Contratado|Contratado', 'won'], ['Declined|Não contratou|No contrató', 'lost']],
        'fields' => [['area', 'Area of law|Área do direito|Área del derecho', 'select', ['Civil', 'Labor', 'Family', 'Criminal', 'Tax']], ['case_number', 'Case number|Número do processo|Número del caso', 'text', []]],
        'lost_reasons' => ['Fees|Honorários|Honorarios', 'No legal merit|Sem viabilidade|Sin viabilidad', 'Hired another lawyer|Contratou outro advogado|Contrató otro abogado'],
        'quick_replies' => [['docs', 'Documents|Documentos|Documentos', 'To analyze your case please send: ID, proof of address and any documents about the matter.|Para analisar seu caso envie: documento, comprovante de endereço e os documentos sobre o assunto.|Para analizar su caso envíe: documento, comprobante de domicilio y los documentos del asunto.']],
        'sequence' => ['Fee proposal follow-up|Retorno da proposta|Seguimiento de propuesta', [[2880, 'Hello! Did you have a chance to review our fee proposal? I am available for any questions.|Olá! Conseguiu avaliar nossa proposta de honorários? Fico à disposição para dúvidas.|¡Hola! ¿Pudo revisar nuestra propuesta de honorarios? Quedo a su disposición.']]],
    ],
    'ecommerce' => [
        'name' => 'E-commerce|E-commerce|E-commerce',
        'pipeline' => 'Orders|Pedidos|Pedidos',
        'stages' => [['Interested|Interessado|Interesado', 'open'], ['Cart sent|Carrinho enviado|Carrito enviado', 'open'], ['Awaiting payment|Aguardando pagamento|Esperando pago', 'open'], ['Paid|Pago|Pagado', 'won'], ['Abandoned|Abandonado|Abandonado', 'lost']],
        'fields' => [['order_number', 'Order number|Número do pedido|Número de pedido', 'text', []], ['tracking', 'Tracking code|Código de rastreio|Código de rastreo', 'text', []]],
        'lost_reasons' => ['Shipping cost|Frete caro|Envío caro', 'Out of stock|Sem estoque|Sin stock', 'Found cheaper|Achou mais barato|Encontró más barato'],
        'quick_replies' => [['rastreio', 'Tracking|Rastreio|Rastreo', 'Your order is on its way! Tracking code: |Seu pedido está a caminho! Código de rastreio: |¡Su pedido va en camino! Código de rastreo: '], ['troca', 'Exchange|Troca|Cambio', 'You can exchange within 7 days of delivery. Send the order number and the reason, please.|Você pode trocar em até 7 dias após a entrega. Envie o número do pedido e o motivo, por favor.|Puede cambiar dentro de 7 días de la entrega. Envíe el número de pedido y el motivo, por favor.']],
        'sequence' => ['Abandoned cart|Carrinho abandonado|Carrito abandonado', [[120, 'Hi! You left items in your cart. Want me to hold them for you?|Olá! Você deixou itens no carrinho. Quer que eu reserve para você?|¡Hola! Dejó artículos en su carrito. ¿Quiere que se los reserve?'], [1440, 'Last call: your cart is still available. Can I help you finish your order?|Última chamada: seu carrinho continua disponível. Posso ajudar a finalizar o pedido?|Última llamada: su carrito sigue disponible. ¿Puedo ayudarle a terminar su pedido?']]],
    ],
];
