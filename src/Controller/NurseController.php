<?php

namespace App\Controller;

use App\Entity\Nurse;
use App\Repository\NurseRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;


final class NurseController extends AbstractController
{
    #[Route('/nurse', name: 'app_nurse_index', methods: ['GET'])]
    public function index(NurseRepository $nurseRepository): JsonResponse
    {
        return $this->json(array_map($this->toArray(...), $nurseRepository->findAll()));
    }

    #[Route('/nurse/new', name: 'app_nurse_new', methods: ['POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        ValidatorInterface $validator
    ): JsonResponse {
        // 1. Leer el JSON
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->json(['error' => 'Invalid JSON'], JsonResponse::HTTP_BAD_REQUEST);
        }

        // 2. Comprobar tipos: los setters de la entidad exigen string
        if (isset($data['licenseNumber']) && is_int($data['licenseNumber'])) {
            $data['licenseNumber'] = (string) $data['licenseNumber'];
        }

        $fields = ['internalId', 'firstName', 'lastName', 'licenseNumber', 'username', 'email', 'shift', 'password'];
        $errors = [];
        foreach ($fields as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                $errors[$field][] = 'Must be a string';
            }
        }
        // profileImageUrl es opcional: string o null
        if (isset($data['profileImageUrl']) && !is_string($data['profileImageUrl'])) {
            $errors['profileImageUrl'][] = 'Must be a string or null';
        }
        if ($errors) {
            return $this->json(['errors' => $errors], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        // 3. Validar la entidad con las restricciones definidas en Nurse.
        $nurse = new Nurse();
        $nurse->setInternalId($data['internalId'] ?? '');
        $nurse->setFirstName($data['firstName'] ?? '');
        $nurse->setLastName($data['lastName'] ?? '');
        $nurse->setLicenseNumber($data['licenseNumber'] ?? '');
        $nurse->setUsername($data['username'] ?? '');
        $nurse->setPassword($data['password'] ?? '');
        $nurse->setEmail($data['email'] ?? '');
        $nurse->setShift($data['shift'] ?? '');
        // Un string vacío se guarda como null (sin imagen), igual que en PUT
        $nurse->setProfileImageUrl(($data['profileImageUrl'] ?? '') !== '' ? $data['profileImageUrl'] : null);

        // 4. Validar las restricciones declaradas en la entidad.
        foreach ($validator->validate($nurse) as $violation) {
            $errors[$violation->getPropertyPath()][] = $violation->getMessage();
        }

        if ($errors) {
            return $this->json(['errors' => $errors], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $nurse->setPassword(password_hash($nurse->getPassword(), PASSWORD_BCRYPT));

        // 5. Guardar
        try {
            $entityManager->persist($nurse);
            $entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Dos peticiones simultáneas pueden pasar la validación a la vez
            return $this->json(['error' => 'Nurse already exists'], JsonResponse::HTTP_CONFLICT);
        }

        // 6. Responder sin el password
        return $this->json($this->toArray($nurse), JsonResponse::HTTP_CREATED);
    }

    #[Route('/nurse/{id<\d+>}', name: 'app_nurse_show', methods: ['GET'])]
    public function show(?Nurse $nurse): JsonResponse
    {
        if (!$nurse) {
            return $this->json(['error' => 'Nurse not found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->json($this->toArray($nurse));
    }

       #[Route('/nurse/{id<\d+>}', name: 'nurse_update', methods: ['PUT'])]
    public function edit(Request $request, ?Nurse $nurse, EntityManagerInterface $entityManager, ValidatorInterface $validator): JsonResponse
    {
        if (!$nurse) {
            return $this->json(['error' => 'Enfermero no encontrado'], 404);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !$data) {
            return $this->json(['error' => 'Datos no válidos'], 400);
        }

        if (array_key_exists('internalId', $data)) {
            return $this->json(['error' => 'El ID interno no se puede modificar'], 422);
        }

        $allowedFields = ['firstName', 'lastName', 'licenseNumber', 'username', 'password', 'email', 'shift', 'profileImageUrl'];
        foreach ($data as $field => $value) {
            if (!in_array($field, $allowedFields, true)) {
                return $this->json(['error' => "El campo '$field' no existe o no se puede modificar"], 422);
            }
            // profileImageUrl también admite null para borrar la imagen
            if (!is_string($value) && !($field === 'profileImageUrl' && $value === null)) {
                return $this->json(['error' => "El campo '$field' debe ser un texto"], 422);
            }
        }

        $this->fill($nurse, $data);

        // fill() convierte a string, así que profileImageUrl se asigna aparte ('' o null → sin imagen).
        // Se asigna antes de validar para que también se aplique Assert\Url.
        if (array_key_exists('profileImageUrl', $data)) {
            $nurse->setProfileImageUrl($data['profileImageUrl'] !== '' ? $data['profileImageUrl'] : null);
        }

        $errors = $this->validationErrors($nurse, $validator);
        if ($errors) {
            return $this->json(['errors' => $errors], 422);
        }

        // Si se cambia la contraseña, se valida y se guarda con hash (igual que en new)
        if (isset($data['password'])) {
            $length = mb_strlen($data['password']);
            if ($length < 8 || $length > 72) {
                return $this->json(['errors' => ['password' => 'Password must be 8 to 72 characters long']], 422);
            }
            $nurse->setPassword(password_hash($data['password'], PASSWORD_BCRYPT));
        }

        $entityManager->flush();

        return $this->json($this->toArray($nurse), 200);
    }

    #[Route('/nurse/{id<\d+>}', name: 'app_nurse_delete', methods: ['DELETE'])]
    public function delete(int $id, NurseRepository $nurseRepository, EntityManagerInterface $entityManager): JsonResponse
    {
        $nurse = $nurseRepository->find($id);

        if (!$nurse) {
            return $this->json([
                'error' => 'Nurse not found'
            ], JsonResponse::HTTP_NOT_FOUND);
        }

        $entityManager->remove($nurse);
        $entityManager->flush();

        return $this->json([
            'message' => 'Nurse deleted successfully'
        ], JsonResponse::HTTP_OK);
    }

    #[Route('/nurse/index', name: 'nurse_index', methods: ['GET'])]
    public function getAll(NurseRepository $nurseRepository): JsonResponse
    {
        return $this->json(array_map($this->toArray(...), $nurseRepository->findAll()));
    }


        #[Route('/nurse/login', name: 'nurse_login', methods: ['POST'])]
    public function login(Request $request, NurseRepository $nurseRepository): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || empty($data['user']) || empty($data['password'])) {
            return $this->json([
                'success' => false,
                'message' => 'El usuario y la contraseña son obligatorios',
            ], JsonResponse::HTTP_BAD_REQUEST);
        }

        $nurse = $nurseRepository->findOneBy(['username' => $data['user']]);

        $stored = $nurse?->getPassword() ?? '';
        $validPassword = password_verify((string) $data['password'], $stored)
            || hash_equals($stored, (string) $data['password']);

        if ($nurse === null || !$validPassword) {
            return $this->json([
                'success' => false,
                'message' => 'Usuario o contraseña incorrectos',
            ], JsonResponse::HTTP_UNAUTHORIZED);
        }

        return $this->json([
            'success' => true,
            'message' => 'Login correcto',
            'nurse' => $this->toArray($nurse),
        ]);
    }

    #[Route('/nurse/name/{name}', name: 'app_nurse_find_by_name', methods: ['GET'])]
    public function findByName(string $name, NurseRepository $nurseRepository): JsonResponse
    {
        $nurse = $nurseRepository->findOneBy(['firstName' => $name]);

        if (!$nurse) {
            return $this->json(['error' => 'Nurse not found'], 404);
        }

        return $this->json($this->toArray($nurse));
    }

    #[Route('/nurse/search', name: 'app_nurse_search', methods: ['GET'])]
    public function search(Request $request, NurseRepository $nurseRepository): JsonResponse
    {
        $name = $request->query->getString('name');
        $shift = $request->query->getString('shift');

        if ($shift !== '' && !in_array($shift, ['morning', 'afternoon', 'night'], true)) {
            return $this->json(
                ['errors' => ['shift' => 'Shift must be morning, afternoon or night']],
                JsonResponse::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        return $this->json(array_map($this->toArray(...), $nurseRepository->search($name, $shift)));
    }

    private function toArray(Nurse $nurse): array
    {
        return [
            'id' => $nurse->getId(),
            'internalId' => $nurse->getInternalId(),
            'firstName' => $nurse->getFirstName(),
            'lastName' => $nurse->getLastName(),
            'licenseNumber' => $nurse->getLicenseNumber(),
            'username' => $nurse->getUsername(),
            'email' => $nurse->getEmail(),
            'shift' => $nurse->getShift(),
            'profileImageUrl' => $nurse->getProfileImageUrl(),
        ];
    }

    private function fill(Nurse $nurse, array $data): void
    {
        $setters = [
            'internalId' => $nurse->setInternalId(...),
            'firstName' => $nurse->setFirstName(...),
            'lastName' => $nurse->setLastName(...),
            'licenseNumber' => $nurse->setLicenseNumber(...),
            'username' => $nurse->setUsername(...),
            'password' => $nurse->setPassword(...),
            'email' => $nurse->setEmail(...),
            'shift' => $nurse->setShift(...),
        ];

        foreach ($setters as $field => $setter) {
            if (array_key_exists($field, $data)) {
                $setter((string) $data[$field]);
            }
        }
    }

    private function validationErrors(Nurse $nurse, ValidatorInterface $validator): array
    {
        $errors = [];
        foreach ($validator->validate($nurse) as $violation) {
            $errors[$violation->getPropertyPath()] = $violation->getMessage();
        }

        return $errors;
    }

}
