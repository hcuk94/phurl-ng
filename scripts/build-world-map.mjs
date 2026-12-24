// Offline reproducible derivation from Natural Earth v5.1.1 (public domain).
// Usage: node scripts/build-world-map.mjs <verified-local-geojson> > includes/data/world-countries.json
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
const expected='6866c877d39cba9c357620878839b336d569f8c662d3cfab4cb1dbe2d39c977f';
const bytes=readFileSync(process.argv[2]);
if (createHash('sha256').update(bytes).digest('hex')!==expected) throw Error('Unexpected Natural Earth source SHA-256');
const source=JSON.parse(bytes);
const point=([lon,lat])=>{
    if (!Number.isFinite(lon)||!Number.isFinite(lat)||lon < -180.001||lon > 180.001||lat < -90.001||lat > 90.001) throw Error('Invalid coordinate');
    return [Math.round((lon+180)*20)/10,Math.round((90-lat)*20)/10].join(',');
};
const paths=source.features.map(f=>{
    const p=f.properties, code=[p.ISO_A2_EH,p.ISO_A2].find(x=>/^[A-Z]{2}$/.test(x||''))||'';
    const polygons=f.geometry.type==='Polygon'?[f.geometry.coordinates]:f.geometry.type==='MultiPolygon'?f.geometry.coordinates:null;
    if (!polygons) throw Error('Unsupported geometry');
    const d=polygons.flatMap(poly=>poly.map(ring=>'M'+ring.map(point).join('L')+'Z')).join('');
    return {code,name:p.ADMIN,d};
});
if(paths.length!==177) throw Error('Unexpected country geometry count');
process.stdout.write(JSON.stringify(paths)+'\n');
