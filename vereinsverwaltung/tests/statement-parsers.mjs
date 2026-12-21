import assert from 'node:assert/strict';
import {csv,day,lines,money,mt940,table} from '../public/statement-parsers.mjs';

assert.equal(day('02.03.24'),'2024-03-02');
assert.equal(day('02.03.'),'');
assert.equal(day('02.03.',2022),'2022-03-02');
assert.equal(money('1.234,56 S'),'-1234,56');
assert.equal(money('12,00-'),'-12,00');
assert.equal(money('-12 H'),'');
assert.equal(money('1.234'),'');
assert.equal(money('EUR 1,23 H'),'1,23');
assert.deepEqual(lines('01.02.23 Kontostand 100,00 H\n02.02.23 02.02.23 Einkauf 42,20 S\n03.02.23 Eingang 2,10 H',2023),
 [{date:'2023-02-02',text:'Einkauf',amount:'-42,20'},{date:'2023-02-03',text:'Eingang',amount:'2,10'}]);
const movements=table(csv('Buchungstag;Verwendungszweck;Soll;Haben;Währung\n01.01.2023;"Test; ""A""";2,00;;EUR\n02.01.2023;B;;2,00;EUR'));
assert.deepEqual(movements.map(r=>r.amount),['-2,00','2,00']);
assert.equal(movements[0].text,'Test; "A"');
assert.throws(()=>table(csv('Datum;Betrag;Währung\n02.01.2023;1;USD')));
const rows=mt940(':60F:C231231EUR3,00\n:61:2312310102D1,20NTRF\n:86:105?20Test\n:62F:C240102EUR1,80');
assert.deepEqual(rows,[{date:'2024-01-02',amount:'-1,20',text:'Test',iban:''}]);
console.log('PASS statement parsers');
