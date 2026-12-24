// Make complete image-scan results actionable without suppressing unfixed CVEs.
import {readFileSync} from 'node:fs';
const report=JSON.parse(readFileSync(process.argv[2],'utf8'));
const packages=new Map(), actionable=[];
for(const result of report.Results||[]) {
    for(const v of result.Vulnerabilities||[]) {
        const key=v.PkgName+' '+v.InstalledVersion;
        const p=packages.get(key)||{high:0,critical:0,withFix:0,withoutFix:0};
        if(v.Severity==='CRITICAL')p.critical++;else p.high++;
        if(v.FixedVersion){p.withFix++;actionable.push([v.VulnerabilityID,key,v.Severity,v.FixedVersion]);}else p.withoutFix++;
        packages.set(key,p);
    }
}
console.log('Package | High | Critical | Fixed version reported | No fix reported');
for(const [key,p] of [...packages].sort((a,b)=>b[1].critical-a[1].critical||b[1].high-a[1].high)) {
    console.log([key,p.high,p.critical,p.withFix,p.withoutFix].join(' | '));
}
console.log('Fixable CVEs:',actionable.length);
for(const v of actionable)console.log(v.join(' | '));
