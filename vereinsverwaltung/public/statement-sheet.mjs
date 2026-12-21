import * as sheet from './vendor/statements/xlsx.mjs';

// Work off the UI thread. Never execute macros or evaluate spreadsheet formulas.
self.onmessage=async({data:file})=>{
 try{
  const book=sheet.read(await file.arrayBuffer(),{type:'array',cellNF:true,cellFormula:true,cellHTML:false,sheetRows:2001});
  if(book.SheetNames.length>20)throw Error();
  const sheets=[];
  for(const [index,name] of book.SheetNames.entries()){
   if(book.Workbook?.Sheets?.[index]?.Hidden)continue;
   const page=book.Sheets[name];
   if(!page['!ref'])continue;
   const range=sheet.utils.decode_range(page['!fullref']||page['!ref']);
   if(range.e.r>1999||range.e.c>100)throw Error();
   const matrix=[];
   for(let r=range.s.r;r<=range.e.r;r++){
    const row=[];
    for(let c=range.s.c;c<=range.e.c;c++){
     const cell=page[sheet.utils.encode_cell({r,c})];
     if(cell?.f)throw Error();
     row.push(cell?.t==='n'&&sheet.SSF.is_date(cell.z||'')?sheet.SSF.format('yyyy-mm-dd',cell.v,{date1904:!!book.Workbook?.WBProps?.date1904}):cell?.v??'');
    }
    matrix.push(row);
   }
   sheets.push({name,matrix});
  }
  self.postMessage({sheets});
 }catch{self.postMessage({error:'Excel-Datei prüfen. Bitte nur Werte ohne Formeln oder Kennwort und höchstens 2.000 Zeilen je Blatt. Alternativ CSV exportieren.'});}
};
