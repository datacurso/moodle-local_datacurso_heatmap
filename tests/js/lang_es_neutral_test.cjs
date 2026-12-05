/* H21: the Spanish (international) pack uses the neutral "usted" register: no voseo and no
   informal second person ("tuteo"), including the message students receive. */
'use strict';
// Cases: MDL-UNIT-041.

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.resolve(__dirname, '../../lang/es/local_datacurso_heatmap.php'), 'utf8');

// Only the translated text is checked, never the string identifiers (`name`, `time`...). A text
// can span several lines, like the default follow-up message students receive.
const texts = Array.from(source.matchAll(/^\$string\['[^']+'\] = '((?:[^'\\]|\\.)*)';$/gm), (match) => match[1]);

// A plain `\b` never matches next to an accented letter without the `u` flag, and `\w` does not
// include accented letters at all, so words are split on "not a letter" with Unicode classes.
const words = (text) => text.toLowerCase().match(/\p{L}+/gu) || [];

// Neutral words that share an ending with a voseo or tuteo form.
const neutral = new Set([
    // Ending in a stressed -ás / -és / -ís.
    'más', 'además', 'demás', 'atrás', 'detrás', 'jamás', 'después', 'través', 'inglés', 'francés',
    'portugués', 'interés', 'país', 'anís',
    // Ending in a stressed -á / -é / -í.
    'está', 'esté', 'aquí', 'allí', 'ahí', 'así', 'sí', 'caché', 'qué', 'café', 'mamá', 'papá',
    // Weekday abbreviation and irregular futures ("podrá" is not a voseo imperative).
    'mié', 'podrá', 'podré', 'tendrá', 'habrá', 'sabrá', 'saldrá', 'hará', 'dirá', 'querrá', 'valdrá',
    'pondrá', 'vendrá',
    // The usted subjunctive of "dar" ("no las dé").
    'dé',
    // Ending in -aste / -iste.
    'existe', 'consiste', 'insiste', 'persiste', 'asiste', 'resiste', 'desiste', 'triste', 'contraste',
    // Ending in -alo / -elo / -ilo / -ala / -ame.
    'intervalo', 'regalo', 'modelo', 'modelos', 'paralelo', 'estilo', 'hilo', 'escala', 'sala', 'examen',
]);

// Each rule names the form it catches and a test on one lower-case word.
const rules = [
    // Voseo present tense: "desactivás", "podés", "recibís".
    ['voseo present tense', (w) => /(ás|és|ís)$/u.test(w)],
    // Voseo imperative: "revisá", "obtené", "elegí"; the future tense ("podrá", "usará") is neutral.
    ['voseo imperative', (w) => /[áéí]$/u.test(w) && !/(ar|er|ir)[áé]$/u.test(w)],
    // Voseo or tuteo imperative with an unaccented pronoun: "Deshabilitalo", "avisame". The usted
    // form carries the accent ("Deshabilítelo", "avíseme").
    ['informal imperative with pronoun', (w) => w.length > 4 && /(alo|alos|ala|alas|elo|ilo|ame)$/u.test(w)
        && !/[áéíóú]/u.test(w)],
    // Tuteo preterite: "elegiste", "Alcanzaste", "abriste".
    ['tuteo preterite', (w) => /(aste|iste)$/u.test(w)],
    // Tuteo present and subjunctive, informal pronouns and regional words.
    ['informal second person', (w) => [
        'tienes', 'puedes', 'quieres', 'necesitas', 'sabes', 'eres', 'estás', 'debes', 'usas', 'eliges',
        'elijas', 'puedas', 'quieras', 'tengas', 'sepas', 'hagas', 'debas', 'necesites', 'desees',
        'tú', 'tu', 'tus', 'te', 'ti', 'contigo', 'vos', 'acá',
    ].includes(w)],
];

/**
 * The informal forms found in one text, as "word (rule)".
 *
 * @param {string} text One Spanish string.
 * @returns {string[]} Offending words with the rule they break.
 */
const offences = (text) => words(text)
    .filter((w) => !neutral.has(w))
    .flatMap((w) => rules.filter(([, matches]) => matches(w)).map(([name]) => `${w} (${name})`));

test('the checker catches the voseo and tuteo forms the scope lists', () => {
    const scope = [
        'Si lo desactivás', 'Deshabilitalo', 'que elijas', 'Todavía no elegiste', 'Alcanzaste el límite diario',
        'Revisá la configuración', 'Podés elegir', 'avisame', 'Si tenés dudas', 'tu curso',
    ];
    scope.forEach((text) => assert.notDeepEqual(offences(text), [], text));
});

test('the checker accepts the neutral usted register', () => {
    const neutraltexts = [
        'Si lo desactiva', 'Deshabilítelo', 'que elija', 'Todavía no eligió', 'Alcanzó el límite diario',
        'Revise la configuración', 'Puede elegir', 'avíseme', 'Los datos se borrarán después de 14 días.',
        'El intervalo está aquí y el modelo existe.', 'Los mensajes se envían a través de Moodle.',
    ];
    neutraltexts.forEach((text) => assert.deepEqual(offences(text), [], text));
});

test('the Spanish pack has no voseo nor informal second person', () => {
    assert.equal(texts.length, (source.match(/^\$string\[/gm) || []).length, 'every string is checked');
    assert.deepEqual(texts.flatMap(offences), []);
});
