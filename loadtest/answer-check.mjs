// Dipanggil tes PHPUnit: mencetak jawaban lib.js untuk kasus di argv (JSON) agar sama dengan AnswerKey.php.
import { answerFor, parseSlots } from './lib.js';
const cases = JSON.parse(process.argv[2]);
console.log(JSON.stringify(cases.map((c) => answerFor(c.username, c.slot, c.draft))));
if (process.argv[3]) { console.log(JSON.stringify(parseSlots(process.argv[3]))); }
