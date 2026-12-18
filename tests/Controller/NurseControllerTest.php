<?php

namespace App\Tests\Controller;

use App\Entity\Nurse;
use App\Repository\NurseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Doctrine\ORM\Tools\SchemaTool;

final class NurseControllerTest extends WebTestCase
{
    private const PASSWORD = 'Secret123!';

        private KernelBrowser $client;

    private static bool $schemaCreated = false;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        
        $params = $this->em()->getConnection()->getParams();
        if (($params['driver'] ?? null) !== 'pdo_sqlite') {
            self::fail('Los tests deben usar SQLite. Revisa DATABASE_URL en .env.test.');
        }

        
        if (!self::$schemaCreated) {
            $em = $this->em();
            $metadata = $em->getMetadataFactory()->getAllMetadata();
            $schemaTool = new SchemaTool($em);
            $schemaTool->dropSchema($metadata);
            $schemaTool->createSchema($metadata);
            self::$schemaCreated = true;
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** Texto único corto (12 caracteres hex). */
    private function token(): string
    {
        return bin2hex(random_bytes(6));
    }

    /** Letras aleatorias a-z, válidas para el Regex de nombre y apellido. */
    private function randomLetters(int $length = 8): string
    {
        $letters = '';
        foreach (str_split(random_bytes($length)) as $byte) {
            $letters .= chr(ord('a') + ord($byte) % 26);
        }

        return ucfirst($letters);
    }

    /** Valid payload for POST /nurse/new (camelCase keys). */
    private function validPayload(array $overrides = []): array
    {
        $token = $this->token();

        return array_merge([
            'internalId' => 'INT-'.$token,
            'firstName' => $this->randomLetters(),
            'lastName' => 'Garcia',
            'licenseNumber' => 'LIC-'.$token,
            'username' => 'user_'.$token,
            'email' => $token.'@example.com',
            'shift' => 'morning',
            'password' => self::PASSWORD,
        ], $overrides);
    }

    /**
     * Crea un enfermero directamente con Doctrine (contraseña en texto plano).
     * $overrides admite firstName, lastName y shift.
     */
    private function createNurseInDb(array $overrides = []): Nurse
    {
        $token = $this->token();

        $nurse = (new Nurse())
            ->setInternalId('INT-'.$token)
            ->setFirstName($overrides['firstName'] ?? $this->randomLetters())
            ->setLastName($overrides['lastName'] ?? 'Lopez')
            ->setLicenseNumber('LIC-'.$token)
            ->setUsername('user_'.$token)
            ->setPassword(self::PASSWORD)
            ->setEmail($token.'@example.com')
            ->setShift($overrides['shift'] ?? 'afternoon');

        $em = $this->em();
        $em->persist($nurse);
        $em->flush();

        return $nurse;
    }

    /** Devuelve un id que seguro que no existe (crea un enfermero y lo borra). */
    private function nonExistentId(): int
    {
        $nurse = $this->createNurseInDb();
        $id = $nurse->getId();

        $em = $this->em();
        $em->remove($nurse);
        $em->flush();

        return $id;
    }

    private function findNurse(int $id): ?Nurse
    {
        return static::getContainer()->get(NurseRepository::class)->find($id);
    }

    private function jsonRequest(string $method, string $uri, array|string $body): void
    {
        $this->client->request(
            $method,
            $uri,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            is_array($body) ? json_encode($body) : $body,
        );
    }

    private function responseData(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true);
    }

    /** GET /nurse/search with the given query and returns the ids of the result, in order. */
    private function searchIds(array $query): array
    {
        $this->client->request('GET', '/nurse/search', $query);
        self::assertResponseStatusCodeSame(200);

        return array_column($this->responseData(), 'id');
    }

    // ------------------------------------------------------------------
    // index: GET /nurse
    // ------------------------------------------------------------------

    public function testIndexReturnsListOfNurses(): void
    {
        // Un enfermero creado debe aparecer en el listado, sin contraseña
        $nurse = $this->createNurseInDb();

        $this->client->request('GET', '/nurse');

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertContains($nurse->getId(), array_column($data, 'id'));
        self::assertArrayNotHasKey('password', $data[0]);
    }

    public function testIndexWithPostReturns405(): void
    {
        // /nurse solo acepta GET
        $this->client->request('POST', '/nurse');

        self::assertResponseStatusCodeSame(405);
    }

    // ------------------------------------------------------------------
    // new: POST /nurse/new
    // ------------------------------------------------------------------

    public function testNewCreatesNurseAndReturns201(): void
    {
        // Valid data: 201 with the nurse in camelCase and without password
        $payload = $this->validPayload();

        $this->jsonRequest('POST', '/nurse/new', $payload);

        self::assertResponseStatusCodeSame(201);
        $data = $this->responseData();
        self::assertIsInt($data['id']);
        self::assertSame($payload['username'], $data['username']);
        self::assertSame($payload['firstName'], $data['firstName']);
        self::assertSame($payload['internalId'], $data['internalId']);
        self::assertSame($payload['licenseNumber'], $data['licenseNumber']);
        self::assertArrayNotHasKey('first_name', $data);
        self::assertArrayNotHasKey('password', $data);
    }

    public function testNewAcceptsLicenseNumberAsInteger(): void
    {
        // licenseNumber sent as a number is stored and returned as a string
        $licenseNumber = random_int(100000000, 999999999);

        $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['licenseNumber' => $licenseNumber]));

        self::assertResponseStatusCodeSame(201);
        self::assertSame((string) $licenseNumber, $this->responseData()['licenseNumber']);
    }

    public function testNewStoresHashedPassword(): void
    {
        // La contraseña se guarda con hash, no en texto plano
        $this->jsonRequest('POST', '/nurse/new', $this->validPayload());
        self::assertResponseStatusCodeSame(201);

        $nurse = $this->findNurse($this->responseData()['id']);
        self::assertNotSame(self::PASSWORD, $nurse->getPassword());
        self::assertTrue(password_verify(self::PASSWORD, $nurse->getPassword()));
    }

    public function testNewWithBrokenJsonReturns400(): void
    {
        // JSON mal formado: 400
        $this->jsonRequest('POST', '/nurse/new', '{"username": ');

        self::assertResponseStatusCodeSame(400);
    }

    public function testNewWithMissingFieldsReturns422(): void
    {
        // JSON válido pero vacío: 422 con un error por cada campo obligatorio
        $this->jsonRequest('POST', '/nurse/new', []);

        self::assertResponseStatusCodeSame(422);
        $errors = $this->responseData()['errors'];
        foreach (['internalId', 'firstName', 'lastName', 'licenseNumber', 'username', 'password', 'email', 'shift'] as $field) {
            self::assertArrayHasKey($field, $errors);
        }
    }

    public function testNewWithInvalidShiftReturns422(): void
    {
        // Turno fuera de morning/afternoon/night: 422
        $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['shift' => 'evening']));

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('shift', $this->responseData()['errors']);
    }

    public function testNewWithNumbersInNameReturns422(): void
    {
        // El nombre solo admite letras y espacios: 422
        $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['firstName' => 'Ana123']));

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('firstName', $this->responseData()['errors']);
    }

    public function testNewWithDuplicateUsernameReturns422(): void
    {
        // Username ya existente (UniqueEntity): 422
        $existing = $this->createNurseInDb();

        $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['username' => $existing->getUsername()]));

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('username', $this->responseData()['errors']);
    }

    // ------------------------------------------------------------------
    // show: GET /nurse/{id}
    // ------------------------------------------------------------------

    public function testShowReturnsNurse(): void
    {
        // Id existente: 200 con sus datos
        $nurse = $this->createNurseInDb();

        $this->client->request('GET', '/nurse/'.$nurse->getId());

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertSame($nurse->getId(), $data['id']);
        self::assertSame($nurse->getUsername(), $data['username']);
        self::assertArrayNotHasKey('password', $data);
    }

    public function testShowWithUnknownIdReturns404(): void
    {
        // Id inexistente: 404
        $this->client->request('GET', '/nurse/'.$this->nonExistentId());

        self::assertResponseStatusCodeSame(404);
    }

    // ------------------------------------------------------------------
    // edit: PUT /nurse/{id}
    // ------------------------------------------------------------------

    public function testEditUpdatesNurse(): void
    {
        // Cambio válido: 200 y el cambio queda guardado
        $nurse = $this->createNurseInDb();
        $newName = $this->randomLetters();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['firstName' => $newName, 'shift' => 'night']);

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertSame($newName, $data['firstName']);
        self::assertSame('night', $data['shift']);
        self::assertSame($newName, $this->findNurse($nurse->getId())->getFirstName());
    }

    public function testEditWithUnknownIdReturns404(): void
    {
        // Id inexistente: 404
        $this->jsonRequest('PUT', '/nurse/'.$this->nonExistentId(), ['firstName' => 'Lucia']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testEditWithBrokenJsonReturns400(): void
    {
        // JSON mal formado: 400
        $nurse = $this->createNurseInDb();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), '{"firstName": ');

        self::assertResponseStatusCodeSame(400);
    }

    public function testEditInternalIdReturns422(): void
    {
        // internalId no se puede modificar: 422 y no cambia
        $nurse = $this->createNurseInDb();
        $originalInternalId = $nurse->getInternalId();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['internalId' => 'INT-'.$this->token()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($originalInternalId, $this->findNurse($nurse->getId())->getInternalId());
    }

    public function testEditUnknownFieldReturns422(): void
    {
        // Campo que no existe en Nurse: 422
        $nurse = $this->createNurseInDb();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['age' => '30']);

        self::assertResponseStatusCodeSame(422);
    }

    public function testEditNonStringValueReturns422(): void
    {
        // Valor que no es texto: 422
        $nurse = $this->createNurseInDb();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['firstName' => 123]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testEditNameWithNumbersReturns422(): void
    {
        // Nombre con números (Regex de la entidad): 422
        $nurse = $this->createNurseInDb();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['firstName' => 'Ana123']);

        self::assertResponseStatusCodeSame(422);
    }

    // ------------------------------------------------------------------
    // delete: DELETE /nurse/{id}
    // ------------------------------------------------------------------

    public function testDeleteRemovesNurse(): void
    {
        // Id existente: 200 y el enfermero ya no está en la base de datos
        $nurse = $this->createNurseInDb();
        $id = $nurse->getId();

        $this->client->request('DELETE', '/nurse/'.$id);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Nurse deleted successfully', $this->responseData()['message']);
        self::assertNull($this->findNurse($id));
    }

    public function testDeleteWithUnknownIdReturns404(): void
    {
        // Id inexistente: 404
        $this->client->request('DELETE', '/nurse/'.$this->nonExistentId());

        self::assertResponseStatusCodeSame(404);
    }

    // ------------------------------------------------------------------
    // getAll: GET /nurse/index
    // ------------------------------------------------------------------

    public function testGetAllReturnsListOfNurses(): void
    {
        // Un enfermero creado debe aparecer en el listado, sin contraseña
        $nurse = $this->createNurseInDb();

        $this->client->request('GET', '/nurse/index');

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertContains($nurse->getId(), array_column($data, 'id'));
        self::assertArrayNotHasKey('password', $data[0]);
    }

    public function testGetAllWithPostReturns405(): void
    {
        // /nurse/index solo acepta GET
        $this->client->request('POST', '/nurse/index');

        self::assertResponseStatusCodeSame(405);
    }

    // ------------------------------------------------------------------
    // login: POST /nurse/login
    // ------------------------------------------------------------------

    public function testLoginWithValidCredentialsReturns200(): void
    {
        // Enfermero creado con Doctrine (texto plano): login correcto
        $nurse = $this->createNurseInDb();

        $this->jsonRequest('POST', '/nurse/login', ['user' => $nurse->getUsername(), 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertTrue($data['success']);
        self::assertArrayNotHasKey('password', $data);

        // The logged-in nurse is returned in the same format as GET /nurse/{id}
        $returned = $data['nurse'];
        self::assertSame($nurse->getId(), $returned['id']);
        self::assertSame($nurse->getUsername(), $returned['username']);
        foreach (['internalId', 'firstName', 'lastName', 'licenseNumber', 'email', 'shift'] as $field) {
            self::assertArrayHasKey($field, $returned);
        }
        self::assertArrayNotHasKey('password', $returned);
    }

    public function testLoginWithWrongPasswordReturns401(): void
    {
        // Contraseña incorrecta: 401
        $nurse = $this->createNurseInDb();

        $this->jsonRequest('POST', '/nurse/login', ['user' => $nurse->getUsername(), 'password' => 'wrong-password']);

        self::assertResponseStatusCodeSame(401);
        self::assertFalse($this->responseData()['success']);
    }

    public function testLoginWithUnknownUserReturns401(): void
    {
        // Usuario que no existe: 401
        $this->jsonRequest('POST', '/nurse/login', ['user' => 'nobody_'.$this->token(), 'password' => self::PASSWORD]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testLoginWithBrokenJsonReturns400(): void
    {
        // JSON mal formado: 400
        $this->jsonRequest('POST', '/nurse/login', '{"user": ');

        self::assertResponseStatusCodeSame(400);
    }

    public function testLoginWithGetReturns405(): void
    {
        // /nurse/login solo acepta POST
        $this->client->request('GET', '/nurse/login');

        self::assertResponseStatusCodeSame(405);
    }

    // ------------------------------------------------------------------
    // findByName: GET /nurse/name/{name}
    // ------------------------------------------------------------------

    public function testFindByNameReturnsNurse(): void
    {
        // Existing (random, unique) name: 200 with its data in camelCase
        $nurse = $this->createNurseInDb();

        $this->client->request('GET', '/nurse/name/'.$nurse->getFirstName());

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertSame($nurse->getId(), $data['id']);
        self::assertSame($nurse->getFirstName(), $data['firstName']);
        self::assertArrayNotHasKey('first_name', $data);
        self::assertArrayNotHasKey('password', $data);
    }

    public function testFindByNameWithUnknownNameReturns404(): void
    {
        // Nombre que no existe: 404
        $this->client->request('GET', '/nurse/name/'.$this->randomLetters(12));

        self::assertResponseStatusCodeSame(404);
    }

    // ------------------------------------------------------------------
    // profileImageUrl (optional, URL or null)
    // ------------------------------------------------------------------

    public function testNewWithProfileImageUrl(): void
    {
        // A valid URL is stored and returned
        $url = 'https://example.com/avatars/'.$this->token().'.png';

        $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['profileImageUrl' => $url]));

        self::assertResponseStatusCodeSame(201);
        $data = $this->responseData();
        self::assertSame($url, $data['profileImageUrl']);
        self::assertSame($url, $this->findNurse($data['id'])->getProfileImageUrl());
    }

    public function testNewWithoutProfileImageUrlReturnsNull(): void
    {
        // Without the field: profileImageUrl is null (the frontend shows the default image)
        $this->jsonRequest('POST', '/nurse/new', $this->validPayload());

        self::assertResponseStatusCodeSame(201);
        $data = $this->responseData();
        self::assertArrayHasKey('profileImageUrl', $data);
        self::assertNull($data['profileImageUrl']);
    }

    public function testNewWithEmptyProfileImageUrlStoresNull(): void
    {
        // An empty string is stored as null
        $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['profileImageUrl' => '']));

        self::assertResponseStatusCodeSame(201);
        self::assertNull($this->responseData()['profileImageUrl']);
    }

    public function testNewWithInvalidProfileImageUrlReturns422(): void
    {
        // Not a URL (or a URL without TLD): 422 on profileImageUrl
        foreach (['not-a-url', 'http://localhost/avatar.png'] as $invalid) {
            $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['profileImageUrl' => $invalid]));

            self::assertResponseStatusCodeSame(422);
            self::assertArrayHasKey('profileImageUrl', $this->responseData()['errors']);
        }
    }

    public function testNewWithNonStringProfileImageUrlReturns422(): void
    {
        // Other types (number, array...): 422 like the other fields
        $this->jsonRequest('POST', '/nurse/new', $this->validPayload(['profileImageUrl' => 123]));

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('profileImageUrl', $this->responseData()['errors']);
    }

    public function testEditUpdatesProfileImageUrl(): void
    {
        // PUT with a new URL: 200 and stored
        $nurse = $this->createNurseInDb();
        $url = 'https://example.com/avatars/'.$this->token().'.png';

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['profileImageUrl' => $url]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($url, $this->responseData()['profileImageUrl']);
        self::assertSame($url, $this->findNurse($nurse->getId())->getProfileImageUrl());
    }

    public function testEditProfileImageUrlToNull(): void
    {
        // PUT with null removes the image
        $nurse = $this->createNurseInDb();
        $nurse->setProfileImageUrl('https://example.com/avatars/old.png');
        $this->em()->flush();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['profileImageUrl' => null]);

        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->responseData()['profileImageUrl']);
        self::assertNull($this->findNurse($nurse->getId())->getProfileImageUrl());
    }

    public function testEditProfileImageUrlToEmptyStringStoresNull(): void
    {
        // PUT with "" is stored as null too
        $nurse = $this->createNurseInDb();
        $nurse->setProfileImageUrl('https://example.com/avatars/old.png');
        $this->em()->flush();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['profileImageUrl' => '']);

        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->responseData()['profileImageUrl']);
        self::assertNull($this->findNurse($nurse->getId())->getProfileImageUrl());
    }

    public function testEditWithInvalidProfileImageUrlReturns422(): void
    {
        // PUT with an invalid URL: 422 on profileImageUrl and the stored value does not change
        $nurse = $this->createNurseInDb();
        $original = 'https://example.com/avatars/'.$this->token().'.png';
        $nurse->setProfileImageUrl($original);
        $this->em()->flush();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['profileImageUrl' => 'not-a-url']);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('profileImageUrl', $this->responseData()['errors']);

        // Forget the in-memory entity (changed but not flushed) and read it again from the database
        $this->em()->clear();
        self::assertSame($original, $this->findNurse($nurse->getId())->getProfileImageUrl());
    }

    public function testEditOtherFieldsStillRequireString(): void
    {
        // null is only allowed for profileImageUrl
        $nurse = $this->createNurseInDb();

        $this->jsonRequest('PUT', '/nurse/'.$nurse->getId(), ['firstName' => null]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testListsIncludeProfileImageUrl(): void
    {
        // GET /nurse and GET /nurse/index return the same format, with profileImageUrl
        $nurse = $this->createNurseInDb();
        $url = 'https://example.com/avatars/'.$this->token().'.png';
        $nurse->setProfileImageUrl($url);
        $this->em()->flush();

        foreach (['/nurse', '/nurse/index'] as $uri) {
            $this->client->request('GET', $uri);

            self::assertResponseStatusCodeSame(200);
            $data = $this->responseData();
            foreach ($data as $item) {
                self::assertArrayHasKey('profileImageUrl', $item);
                self::assertArrayNotHasKey('password', $item);
            }
            $byId = array_column($data, null, 'id');
            self::assertSame($url, $byId[$nurse->getId()]['profileImageUrl']);
        }
    }
    // search: GET /nurse/search?name=&shift=
    // ------------------------------------------------------------------

    public function testSearchByPartialFirstName(): void
    {
        // Part of the first name finds the nurse, in the same format as GET /nurse/{id}
        $nurse = $this->createNurseInDb();

        $this->client->request('GET', '/nurse/search', ['name' => substr($nurse->getFirstName(), 2, 5)]);

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertContains($nurse->getId(), array_column($data, 'id'));
        foreach ($data as $item) {
            self::assertArrayHasKey('firstName', $item);
            self::assertArrayNotHasKey('password', $item);
        }
    }

    public function testSearchByPartialLastName(): void
    {
        // Part of the last name also finds the nurse
        $nurse = $this->createNurseInDb(['lastName' => $this->randomLetters(10)]);

        self::assertSame([$nurse->getId()], $this->searchIds(['name' => substr($nurse->getLastName(), 1, 6)]));
    }

    public function testSearchIsCaseInsensitive(): void
    {
        // Upper or lower case in the query does not matter
        $nurse = $this->createNurseInDb();

        self::assertSame([$nurse->getId()], $this->searchIds(['name' => strtoupper($nurse->getFirstName())]));
        self::assertSame([$nurse->getId()], $this->searchIds(['name' => strtolower($nurse->getFirstName())]));
    }

    public function testSearchByFullName(): void
    {
        // "firstName lastName" finds the nurse
        $nurse = $this->createNurseInDb(['lastName' => $this->randomLetters(10)]);

        $fullName = strtolower($nurse->getFirstName().' '.$nurse->getLastName());

        self::assertSame([$nurse->getId()], $this->searchIds(['name' => $fullName]));
    }

    public function testSearchByShift(): void
    {
        // Only nurses of the given shift are returned
        $night = $this->createNurseInDb(['shift' => 'night']);
        $morning = $this->createNurseInDb(['shift' => 'morning']);

        $this->client->request('GET', '/nurse/search', ['shift' => 'night']);

        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertContains($night->getId(), array_column($data, 'id'));
        self::assertNotContains($morning->getId(), array_column($data, 'id'));
        self::assertSame(['night'], array_values(array_unique(array_column($data, 'shift'))));
    }

    public function testSearchByNameAndShift(): void
    {
        // Name and shift together: both have to match
        $lastName = $this->randomLetters(10);
        $night = $this->createNurseInDb(['lastName' => $lastName, 'shift' => 'night']);
        $this->createNurseInDb(['lastName' => $lastName, 'shift' => 'morning']);

        self::assertSame([$night->getId()], $this->searchIds(['name' => $lastName, 'shift' => 'night']));
    }

    public function testSearchIsOrderedByLastNameAndFirstName(): void
    {
        // Results are sorted by last name, then first name
        $prefix = $this->randomLetters(10);
        $c = $this->createNurseInDb(['firstName' => $prefix.'b', 'lastName' => 'Zuniga']);
        $b = $this->createNurseInDb(['firstName' => $prefix.'b', 'lastName' => 'Alonso']);
        $a = $this->createNurseInDb(['firstName' => $prefix.'a', 'lastName' => 'Alonso']);

        self::assertSame([$a->getId(), $b->getId(), $c->getId()], $this->searchIds(['name' => $prefix]));
    }

    public function testSearchTreatsWildcardsLiterally(): void
    {
        // "%" and "_" are searched as text, not as LIKE wildcards (no name contains them)
        $this->createNurseInDb();

        self::assertSame([], $this->searchIds(['name' => '%']));
        self::assertSame([], $this->searchIds(['name' => '_']));
    }

    public function testSearchWithoutResultsReturnsEmptyArray(): void
    {
        // No match: 200 with [], not 404
        $this->client->request('GET', '/nurse/search', ['name' => 'zz'.$this->randomLetters(12)]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseData());
    }

    public function testSearchWithoutParametersReturnsAllNurses(): void
    {
        // No parameters: every nurse
        $nurse = $this->createNurseInDb();
        $total = count(static::getContainer()->get(NurseRepository::class)->findAll());

        $ids = $this->searchIds([]);

        self::assertContains($nurse->getId(), $ids);
        self::assertCount($total, $ids);
    }

    public function testSearchWithEmptyParametersReturnsAllNurses(): void
    {
        // Empty parameters are ignored: every nurse
        $nurse = $this->createNurseInDb();
        $total = count(static::getContainer()->get(NurseRepository::class)->findAll());

        $ids = $this->searchIds(['name' => '', 'shift' => '']);

        self::assertContains($nurse->getId(), $ids);
        self::assertCount($total, $ids);
    }

    public function testSearchWithInvalidShiftReturns422(): void
    {
        // Shift other than morning/afternoon/night: 422 with errors.shift
        $this->client->request('GET', '/nurse/search', ['shift' => 'evening']);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('shift', $this->responseData()['errors']);
    }

    public function testSearchWithPostReturns405(): void
    {
        // /nurse/search only accepts GET
        $this->client->request('POST', '/nurse/search');

        self::assertResponseStatusCodeSame(405);
    }

    // ------------------------------------------------------------------
    // CORS (NelmioCorsBundle)
    // ------------------------------------------------------------------

    public function testCorsPreflightFromAllowedOrigin(): void
    {
        // The browser sends OPTIONS before a JSON POST from another origin
        $this->client->request('OPTIONS', '/nurse/new', [], [], [
            'HTTP_ORIGIN' => 'http://localhost:4200',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Content-Type',
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', 'http://localhost:4200');
        $methods = $this->client->getResponse()->headers->get('Access-Control-Allow-Methods');
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            self::assertStringContainsString($method, $methods);
        }
        self::assertStringContainsStringIgnoringCase('content-type', $this->client->getResponse()->headers->get('Access-Control-Allow-Headers'));
    }

    public function testCorsGetFromAllowedOrigin(): void
    {
        // A simple GET from the Angular app gets the Allow-Origin header
        $this->client->request('GET', '/nurse', [], [], ['HTTP_ORIGIN' => 'http://localhost:4200']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', 'http://localhost:4200');
    }

    public function testCorsGetFromNotAllowedOrigin(): void
    {
        // Any other origin does not get the header, so the browser blocks the response
        $this->client->request('GET', '/nurse', [], [], ['HTTP_ORIGIN' => 'http://localhost:3000']);

        self::assertResponseNotHasHeader('Access-Control-Allow-Origin');
    }
}
