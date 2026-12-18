"""Adds mailcow-pm's verdict to the results of service-setting-types.php (feature 015).

  python3 -I service-setting-types.py <directory holding mailcow_pm/Types.py> < php.json > out.json

For every value upstream's Types.php accepts, `pmAccepts` says whether mailcow_pm.Types.valid()
takes the stored form, which decides whether the container uses the value or ignores it. It is
null for a value that is not valid UTF-8: the table `service_settings` cannot hold it.
"""
import base64
import importlib.util
import json
import platform
import sys

spec = importlib.util.spec_from_file_location('mailcow_pm_types', sys.argv[1] + '/mailcow_pm/Types.py')
types = importlib.util.module_from_spec(spec)
spec.loader.exec_module(types)

document = json.load(sys.stdin)
definitions = document.pop('definitions')

for case_id, result in document['results'].items():
    normalized = result['normalize']
    if normalized is None:
        continue
    if isinstance(normalized, dict):
        try:
            base64.b64decode(normalized['$b64']).decode('utf-8')
        except UnicodeDecodeError:
            result['pmAccepts'] = None
            continue
    result['pmAccepts'] = bool(types.valid(definitions[case_id], normalized))

document['python'] = platform.python_version()
json.dump(document, sys.stdout, ensure_ascii=False, sort_keys=True, indent=1)
sys.stdout.write('\n')
