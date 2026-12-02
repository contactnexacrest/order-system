"""D-441: builds the destination-market country list from the World Bank FY2027 snapshot (world-bank-income-fy2027.json)
and the owner's rules (register D-441 point 2). Prints JSON rows: name, iso3, wb_group, market, reason.
Usage: python3 -I generate.py <names.json (the app's country list)> > rows.json"""
import json, os, sys

HERE = os.path.dirname(os.path.abspath(__file__))
wb = {e['id']: e for e in json.load(open(os.path.join(HERE, 'world-bank-income-fy2027.json')))['economies']}
names = json.load(open(sys.argv[1]))
ADD = ['American Samoa', 'Antigua and Barbuda', 'Aruba', 'Bermuda', 'British Virgin Islands', 'Cayman Islands', 'Curacao',
       'Faroe Islands', 'French Polynesia', 'Gibraltar', 'Greenland', 'Guam', 'Guernsey', 'Isle of Man', 'Jersey',
       'Marshall Islands', 'Micronesia', 'Nauru', 'New Caledonia', 'Northern Mariana Islands', 'Palau', 'Palestine',
       'Puerto Rico', 'Saint Kitts and Nevis', 'Saint Martin', 'Saint Vincent and the Grenadines', 'Sao Tome and Principe',
       'Sint Maarten', 'Turks and Caicos Islands', 'Tuvalu', 'US Virgin Islands']
ISO3 = {  # the app's names → World Bank codes where they differ from a plain lookup
    'Bahamas': 'BHS', 'Bolivia': 'BOL', 'Brunei': 'BRN', 'Cape Verde': 'CPV', 'Congo': 'COG', 'DR Congo': 'COD', 'Czech Republic': 'CZE',
    'Egypt': 'EGY', 'Eswatini': 'SWZ', 'Gambia': 'GMB', 'Hong Kong': 'HKG', 'Iran': 'IRN', 'Ivory Coast': 'CIV', 'Kosovo': 'XKX', 'Kyrgyzstan': 'KGZ',
    'Laos': 'LAO', 'Macau': 'MAC', 'Micronesia': 'FSM', 'Moldova': 'MDA', 'North Korea': 'PRK', 'Palestine': 'PSE', 'Russia': 'RUS',
    'Saint Lucia': 'LCA', 'Slovakia': 'SVK', 'South Korea': 'KOR', 'Syria': 'SYR', 'Taiwan': 'TWN', 'Tanzania': 'TZA', 'Timor-Leste': 'TLS',
    'Turkey': 'TUR', 'Vatican City': 'VAT', 'Venezuela': 'VEN', 'Vietnam': 'VNM', 'Yemen': 'YEM', 'Guernsey': 'CHI', 'Jersey': 'CHI',
    'Curacao': 'CUW', 'Saint Martin': 'MAF', 'Sint Maarten': 'SXM', 'US Virgin Islands': 'VIR', 'British Virgin Islands': 'VGB',
    'Saint Kitts and Nevis': 'KNA', 'Saint Vincent and the Grenadines': 'VCT', 'Sao Tome and Principe': 'STP', 'Puerto Rico': 'PRI',
    'Turks and Caicos Islands': 'TCA', 'Nauru': 'NRU', 'Somalia': 'SOM',
}
byname = {e['name'].lower(): e['id'] for e in wb.values()}
PREMIUM = {'United States', 'Canada', 'United Kingdom', 'Ireland', 'Germany', 'France', 'Belgium', 'Netherlands', 'Luxembourg', 'Austria',
           'Switzerland', 'Denmark', 'Sweden', 'Norway', 'Finland', 'Iceland', 'Australia', 'New Zealand', 'Japan', 'South Korea',
           'Singapore', 'Hong Kong', 'Taiwan', 'Israel'}
GULF = {'Bahrain', 'Kuwait', 'Oman', 'Qatar', 'Saudi Arabia', 'United Arab Emirates'}
PRODUCERS = {'Italy', 'Spain', 'Portugal', 'China', 'Turkey', 'Brazil', 'Iran'}
KEEP_VALUE = {'Sri Lanka', 'Vietnam'}
GROUP = {'High income': 'high', 'Upper middle income': 'upper_middle', 'Lower middle income': 'lower_middle', 'Low income': 'low'}
rows = []
for n in sorted(set(names) | set(ADD)):
    iso3 = ISO3.get(n) or byname.get(n.lower())
    g = GROUP.get(wb[iso3]['income']) if iso3 in wb else ('high' if n in ('Taiwan', 'Vatican City') else None)
    if n in GULF:
        m, why = 'gulf', 'GCC state'
    elif n in PREMIUM:
        m, why = 'premium', 'Established rich buyer market'
    elif n in KEEP_VALUE:
        m, why = 'value', 'Moved up in July 2026; kept in Value (D-441)'
    elif n in PRODUCERS:
        m, why = 'standard', 'Stone-producing rival (D-441)'
    elif g in ('high', 'upper_middle'):
        m, why = 'standard', 'High income, not on the Premium list' if g == 'high' else 'Upper-middle income'
    elif g in ('lower_middle', 'low'):
        m, why = 'value', 'Lower-middle income' if g == 'lower_middle' else 'Low income'
    else:
        m, why = 'standard', 'No World Bank group — starts in Standard'
    rows.append({'name': n, 'iso3': iso3 if iso3 else None, 'wb_group': g, 'market': m, 'reason': why})
print(json.dumps(rows, ensure_ascii=False, indent=0))
