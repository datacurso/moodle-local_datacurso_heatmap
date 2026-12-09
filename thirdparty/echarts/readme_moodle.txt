Apache ECharts 5.6.0 (Apache License 2.0) in amd/src/echarts.js.

Import into Moodle:

- Download the npm package: npm pack echarts@5.6.0 (sha256 of echarts-5.6.0.tgz:
  e1b82487dd7f8d9f0438eec1f1433051148e0095ac7a15d4db890afda45cf610).
- Copy package/dist/echarts.min.js to amd/src/echarts.js, unchanged. It is the official UMD build; it
  carries the Apache licence header and registers itself with RequireJS (define(["exports"], ...)).
- Copy package/LICENSE and package/NOTICE to thirdparty/echarts/.
- Update the version in thirdpartylibs.xml. Moodle's eslint ignores the file because it is listed there.
- Rebuild amd/build/echarts.min.js with the official Moodle toolchain (grunt amd), in a copy of Moodle
  that uses the npm-shrinkwrap.json of the Moodle release, never with a local node_modules.
- The module is loaded on demand by amd/src/charts.js; the version string is checked by
  tests/js/echarts_vendor_test.cjs.
