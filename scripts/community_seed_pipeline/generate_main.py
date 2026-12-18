#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline - Part 2: Main Generator
Generates 1000+ Kenyan agricultural posts and writes to JSONL
"""
import json
import sys
import os

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from generate_posts import generate_batch, OUTPUT

def main():
    all_posts = []

    # Maize posts (200 posts)
    maize_titles = [
        "Maize planting tip #{i}: Early long rains planting",
        "Maize tip #{i}: Certified seed for better germination",
        "Maize tip #{i}: 75cm x 25cm spacing rule",
        "Maize tip #{i}: CAN top-dressing at 6 weeks",
        "Maize tip #{i}: Scout for fall armyworm weekly",
    ]
    maize_bodies = [
        "Plant maize as soon as long rains start in March-April. Early planting catches full season.",
        "Buy certified maize seed from KALRO outlets. Higher germination, free of diseases.",
        "Plant at 75cm between rows, 25cm between holes, two seeds per hole.",
        "Apply Calcium Ammonium Nitrate when maize is knee-high. One teaspoon per plant.",
        "Walk maize plot every week looking for fall armyworm signs.",
    ]
    all_posts.extend(generate_batch("maize", 200, "Trans Nzoia", "guide",
        maize_titles, maize_bodies, "KALRO", "Maize production guide for Kenyan smallholders",
        "https://kalro.org/maize", 2025))

    # Dairy posts (150 posts)
    dairy_titles = [
        "Dairy tip #{i}: Napier grass feeding",
        "Dairy tip #{i}: Water needs for milking cows",
        "Dairy tip #{i}: Signs of heat in dairy cows",
        "Dairy tip #{i}: Colostrum for newborn calves",
        "Dairy tip #{i}: Mastitis detection",
    ]
    dairy_bodies = [
        "Napier grass is best fodder for dairy cows. Cut at 1-1.5m height.",
        "A milking cow needs 60-100 litres of clean water daily.",
        "Mounting other cows, restlessness, clear mucus discharge - time for insemination.",
        "Feed colostrum within 2 hours of birth for calf immunity.",
        "Check for swollen quarters, clots in milk. Strip test each quarter every morning.",
    ]
    all_posts.extend(generate_batch("dairy", 150, "Uasin Gishu", "guide",
        dairy_titles, dairy_bodies, "KALRO", "Dairy cattle production guide Kenya",
        "https://kalro.org/dairy-production", 2025))

    # Poultry posts (150 posts)
    poultry_titles = [
        "Poultry tip #{i}: Kienyeji chicken housing",
        "Poultry tip #{i}: Chick brooding temperature",
        "Poultry tip #{i}: Vaccination schedule for layers",
        "Poultry tip #{i}: Layer feed from 18 weeks",
        "Poultry tip #{i}: Kienyeji egg collection",
    ]
    poultry_bodies = [
        "Build raised poultry house with good ventilation. 1 square foot per bird.",
        "Start at 35°C for first week, reduce by 3°C each week until feathered at 6 weeks.",
        "Marek's at day 1, Newcastle at 2-4 weeks, fowl pox at 6-8 weeks.",
        "Switch to layers mash at 18 weeks or when first egg appears.",
        "Collect eggs 2-3 times daily. Store pointed-end down in cool place.",
    ]
    all_posts.extend(generate_batch("poultry", 150, "Kiambu", "guide",
        poultry_titles, poultry_bodies, "KALRO", "Poultry production guide Kenya",
        "https://kalro.org/poultry-production", 2025))

    # Livestock posts (100 posts)
    livestock_titles = [
        "Livestock tip #{i}: Goat housing in Kenya",
        "Livestock tip #{i}: Sheep breeding season",
        "Livestock tip #{i}: Pig feeding guide",
        "Livestock tip #{i}: Beef cattle water needs",
        "Livestock tip #{i}: Goat vaccination",
    ]
    livestock_bodies = [
        "Build raised goat shed with slatted floor. Each goat needs 1.5-2 square metres.",
        "Most Kenyan sheep breeds breed year-round. Rams should be healthy.",
        "Pigs eat kitchen waste, maize bran, and vegetables. Avoid raw meat.",
        "A beef cow drinks 40-60 litres of water daily. Always provide clean water.",
        "Vaccinate goats against goat pox and CCPP.",
    ]
    all_posts.extend(generate_batch("livestock", 100, "Nakuru", "guide",
        livestock_titles, livestock_bodies, "KALRO", "Livestock production guide Kenya",
        "https://kalro.org/livestock-production", 2025))

    # Vegetables posts (150 posts)
    vegetables_titles = [
        "Vegetable tip #{i}: Tomato staking",
        "Vegetable tip #{i}: Sukuma wiki spacing",
        "Vegetable tip #{i}: Onion nursery",
        "Vegetable tip #{i}: Vegetable watering schedule",
        "Vegetable tip #{i}: Kitchen garden",
    ]
    vegetables_bodies = [
        "Stake tomatoes early to keep fruits off the ground.",
        "Plant sukuma wiki 45cm apart in rows 60cm apart.",
        "Start onions in nursery bed, transplant after 6-8 weeks.",
        "Water vegetables early morning or evening.",
        "Start kitchen garden near house for tomatoes, sukuma wiki, onions.",
    ]
    all_posts.extend(generate_batch("vegetables", 150, "Kiambu", "guide",
        vegetables_titles, vegetables_bodies, "KALRO", "Vegetable production guide Kenya",
        "https://kalro.org/vegetable-production", 2025))

    # Fruits posts (100 posts)
    fruits_titles = [
        "Fruit tip #{i}: Mango planting",
        "Fruit tip #{i}: Avocado spacing",
        "Fruit tip #{i}: Banana mat",
        "Fruit tip #{i}: Citrus pruning",
        "Fruit tip #{i}: Papaya planting",
    ]
    fruits_bodies = [
        "Plant mango trees 10m apart. Full sun and well-drained soil.",
        "Plant avocado trees 8-10m apart. Hass and Fuerte varieties.",
        "Banana mats need lots of organic matter. Apply manure and mulch.",
        "Prune citrus trees after harvest to remove dead branches.",
        "Papaya grows fast and bears fruit in 6-9 months.",
    ]
    all_posts.extend(generate_batch("fruits", 100, "Kirinyaga", "guide",
        fruits_titles, fruits_bodies, "KALRO", "Fruit production guide Kenya",
        "https://kalro.org/fruit-production", 2025))

    # Potatoes posts (80 posts)
    potatoes_titles = [
        "Potato tip #{i}: Seed potato selection",
        "Potato tip #{i}: Hilling potato plants",
        "Potato tip #{i}: Potato blight prevention",
        "Potato tip #{i}: Potato spacing",
        "Potato tip #{i}: Potato harvest timing",
    ]
    potatoes_bodies = [
        "Use certified seed potatoes from KALRO. Avoid using tubers from last harvest.",
        "Heap soil around potato stems as plants grow. Prevents tubers turning green.",
        "Spray with copper-based fungicide early. Remove infected leaves immediately.",
        "Plant potato tubers 30cm apart in rows 75cm apart.",
        "Harvest when plant leaves turn yellow and die back. Cure in shade.",
    ]
    all_posts.extend(generate_batch("potatoes", 80, "Nakuru", "guide",
        potatoes_titles, potatoes_bodies, "KALRO", "Potato production guide Kenya",
        "https://kalro.org/potato-production", 2025))

    # Legumes posts (70 posts)
    legumes_titles = [
        "Legume tip #{i}: Bean planting",
        "Legume tip #{i}: Rhizobium inoculation",
        "Legume tip #{i}: Cowpea spacing",
        "Legume tip #{i}: Bean storage",
        "Legume tip #{i}: Intercropping beans",
    ]
    legumes_bodies = [
        "Plant beans at start of rains. Spacing 30cm between rows, 15cm between plants.",
        "Coat bean seeds with Rhizobium inoculant before planting. Fixes nitrogen.",
        "Plant cowpeas 45cm apart. Drought tolerant and good for dry areas.",
        "Store beans in airtight containers. Add ash to prevent weevils.",
        "Intercrop beans with maize. Beans fix nitrogen, maize needs nitrogen.",
    ]
    all_posts.extend(generate_batch("legumes", 70, "Kitale", "guide",
        legumes_titles, legumes_bodies, "KALRO", "Legume production guide Kenya",
        "https://kalro.org/legume-production", 2025))

    # Cash crops posts (100 posts)
    cash_crops_titles = [
        "Cash crop tip #{i}: Maize farming",
        "Cash crop tip #{i}: Coffee harvesting",
        "Cash crop tip #{i}: Tea plucking",
        "Cash crop tip #{i}: Macadamia spacing",
        "Cash crop tip #{i}: Cassava farming",
    ]
    cash_crops_bodies = [
        "Plant maize early with long rains for best yields.",
        "Pick coffee cherries when red and ripe. Process within 24 hours.",
        "Pluck tea leaves every 7-14 days.",
        "Plant macadamia trees 9m apart. Bear fruit in 5-7 years.",
        "Plant cassava cuttings at 1m x 1m spacing.",
    ]
    all_posts.extend(generate_batch("cash-crops", 100, "Nyeri", "guide",
        cash_crops_titles, cash_crops_bodies, "KALRO", "Cash crop production guide Kenya",
        "https://kalro.org/cash-crops-production", 2025))

    # Pests & diseases posts (80 posts)
    pests_titles = [
        "Pest tip #{i}: Fall armyworm scouting",
        "Pest tip #{i}: Aphid control",
        "Pest tip #{i}: Tuta absoluta in tomatoes",
        "Pest tip #{i}: Whitefly control",
        "Pest tip #{i}: Cutworm protection",
    ]
    pests_bodies = [
        "Look for ragged leaves and frass in maize whorls. Scout weekly.",
        "Aphids cluster on young shoots. Spray with neem extract.",
        "Tomato leaf miner makes tunnels in leaves. Remove infected leaves.",
        "Whiteflies suck sap and spread viruses. Use yellow sticky traps.",
        "Cutworms cut seedlings at soil level. Use collars around stems.",
    ]
    all_posts.extend(generate_batch("pests", 80, "Kakamega", "question",
        pests_titles, pests_bodies, "KALRO", "Pest management guide Kenya",
        "https://kalro.org/pest-management", 2025))

    # Soil posts (80 posts)
    soil_titles = [
        "Soil tip #{i}: Soil testing",
        "Soil tip #{i}: Lime application",
        "Soil tip #{i}: Compost making",
        "Soil tip #{i}: Manure application",
        "Soil tip #{i}: Soil erosion control",
    ]
    soil_bodies = [
        "Test your soil before applying fertilizer. KALRO offers soil testing.",
        "If soil is acidic, apply agricultural lime. Raises pH.",
        "Mix green and brown plant materials, manure, and soil.",
        "Apply well-decomposed manure before planting.",
        "Plant grass strips on contours to stop soil erosion.",
    ]
    all_posts.extend(generate_batch("soil", 80, "Kitale", "guide",
        soil_titles, soil_bodies, "KALRO", "Soil management guide Kenya",
        "https://kalro.org/soil-management", 2025))

    # Irrigation posts (60 posts)
    irrigation_titles = [
        "Irrigation tip #{i}: Drip irrigation",
        "Irrigation tip #{i}: Watering schedule",
        "Irrigation tip #{i}: Water pan",
        "Irrigation tip #{i}: Irrigation timing",
        "Irrigation tip #{i}: Furrow irrigation",
    ]
    irrigation_bodies = [
        "Drip irrigation saves water and delivers directly to plant roots.",
        "Water deeply but less often. Encourages deeper roots.",
        "Dig water pan to collect rainwater runoff. Line with plastic.",
        "Irrigate early morning or late evening to reduce evaporation.",
        "For furrow irrigation, level field and make furrows 75cm apart.",
    ]
    all_posts.extend(generate_batch("irrigation", 60, "Machakos", "guide",
        irrigation_titles, irrigation_bodies, "KALRO", "Irrigation guide Kenya",
        "https://kalro.org/irrigation-management", 2025))

    # Weather posts (60 posts)
    weather_titles = [
        "Weather tip #{i}: Kenya Met Department forecast",
        "Weather tip #{i}: Long rains planting",
        "Weather tip #{i}: Short rains planting",
        "Weather tip #{i}: Dry season preparation",
        "Weather tip #{i}: Frost in highlands",
    ]
    weather_bodies = [
        "Check Kenya Met Department forecast before planting your crops.",
        "Long rains run March-May. Plant maize and beans at start.",
        "Short rains run October-December. Plant fast-maturing crops.",
        "January-February and June-July are dry. Store water and feed.",
        "Highland areas like Nakuru can get frost. Plant frost-tolerant crops.",
    ]
    all_posts.extend(generate_batch("weather", 60, "Nakuru", "guide",
        weather_titles, weather_bodies, "Kenya Met Department", "Kenya weather forecast guide",
        "https://meteo.go.ke", 2025))

    # Market posts (60 posts)
    market_titles = [
        "Market tip #{i}: Market prices checking",
        "Market tip #{i}: Selling produce safety",
        "Market tip #{i}: Produce grading",
        "Market tip #{i}: Bulk selling",
        "Market tip #{i}: Transport costs",
    ]
    market_bodies = [
        "Always check current market prices before selling. Prices vary by county.",
        "Never send money before you see the produce. Meet buyers in public.",
        "Grade your produce before selling. Grade 1 fetches higher prices.",
        "Sell through farmer groups for better bargaining power.",
        "Factor in transport costs when setting prices.",
    ]
    all_posts.extend(generate_batch("market", 60, "Nairobi", "market",
        market_titles, market_bodies, "KALRO", "Market information Kenya",
        "https://kalro.org/market-info", 2025))

    # Fish & bees posts (40 posts)
    fish_bees_titles = [
        "Fish & Bees tip #{i}: Fish pond",
        "Fish & Bees tip #{i}: Beekeeping start",
        "Fish & Bees tip #{i}: Fish feeding",
        "Fish & Bees tip #{i}: Honey harvest",
        "Fish & Bees tip #{i}: Pond water quality",
    ]
    fish_bees_bodies = [
        "Build fish pond in clayey soil area. Stock with tilapia fingerlings.",
        "Start with 2-3 beehives. Place away from paths, near flowering plants.",
        "Feed fish twice daily at same time. Use commercial feed.",
        "Harvest honey at night or early morning. Use smoker to calm bees.",
        "Test pond water regularly. Tilapia need dissolved oxygen.",
    ]
    all_posts.extend(generate_batch("fish-bees", 40, "Kisumu", "guide",
        fish_bees_titles, fish_bees_bodies, "KALRO", "Fish & Bees production Kenya",
        "https://kalro.org/fish-bees-production", 2025))

    # Write all posts
    os.makedirs(os.path.dirname(OUTPUT), exist_ok=True)
    with open(OUTPUT, 'w', encoding='utf-8') as f:
        for post in all_posts:
            f.write(json.dumps(post, ensure_ascii=False) + '\n')

    total = len(all_posts)
    print(f"Generated {total} posts in {OUTPUT}")
    print(f"Circle distribution:")
    from collections import Counter
    circle_counts = Counter(p['circle_slug'] for p in all_posts)
    for circle, count in sorted(circle_counts.items()):
        print(f"  {circle}: {count}")

if __name__ == "__main__":
    main()